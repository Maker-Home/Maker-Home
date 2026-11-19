<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Registrations;

use App\Contracts\People\PersonRecords;
use App\Contracts\PermissionAnswer;
use App\Contracts\RateLimits\RefusedCredentialLimit;
use App\Contracts\RateLimits\TargetLimit;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Purchases\PurchaseSubjectType;
use App\Enums\Purchases\PurchaseType;
use App\Http\Requests\Registrations\StartEventPurchaseRequest;
use App\Http\Resources\Purchases\PurchaseStarted;
use App\Models\Events\Event;
use App\Models\Purchases\Purchase;
use App\Services\Purchases\PurchaseCallers;
use App\Services\Purchases\Purchases;
use App\Services\Registrations\EventPurchases;
use App\Services\Registrations\EventWalkInCodes;
use App\Services\SignInPages\AddressFingerprints;
use App\Support\Api\AddressFacts;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Purchases\PurchaseReplacement;
use App\Support\RateLimits\RateLimitTarget;
use App\Support\Refusal;
use App\Support\Registrations\EventPurchaseAsk;

/**
 * Buy seats at an event (docs/design.md EVT-4, EVT-6, AGE-6, R419, R524): the page that registers a person
 * who is not signed in calls it, and so does a member's panel to pay with a card that is not saved. It
 * opens a purchase that holds the seats for a few minutes, with the secret that reaches it, and makes no
 * person, no registration and no invoice: paying the purchase at a checkout, or completing it where there
 * is nothing to pay, does that, with the purchase's own operations.
 *
 * A caller nobody signed in types a name, an email, and the date of birth where the event asks it, and
 * may register children along with themselves, each a name and a date of birth;
 * a parent who only registers a child says they do not attend. A caller signed in types none of that and
 * names their children on record. The checks of registering run in their order, asked of the people as
 * typed, and the first that refuses says what is missing. Each seat is priced at the member's price for a
 * member in good standing or in grace, and at the nonmember's otherwise, with the materials fee. Of two
 * people wanting the last seat at once, one holds it and the other is refused that the event is full.
 *
 * Opening a purchase cancels no other by itself, so a stranger who types an address stops no purchase of
 * its owner (SEC-13). A caller not signed in who goes back sends `replacementFor`, the id and the secret
 * of the purchase of seats at this event they started before, and that one is canceled first, so its
 * seats are not counted against the new one; a buyer signed in has their own canceled. Either stays open
 * where the new one is refused, and one whose charge is not settled refuses `paymentUnderWay`. A wrong
 * secret is answered as a purchase that does not exist, and counted against the caller's address.
 *
 * The email typed is looked up for one thing alone: an address on file for a person blocked from
 * registering is refused in words that give no reason, and an email to it says why and until when
 * (EVT-4, EVT-21). Every other answer is the same whatever is on file. The email typed is counted under
 * the one count every message to a typed address shares, and one address is given only a few free seats
 * at one event in a day.
 *
 * A person let in at the door sends the event walk-in code the instructor's card showed (EVT-40), and buys
 * their own one seat with it, signed in or not: it lifts registration that has closed, an event that has
 * started, a full event, a certification the course requires and an event for members, and the bounds on
 * the seats of one address are not asked. A code that is wrong, of another event or no longer open is
 * refused as one, and a wrong one is counted against the caller's address as a refused credential.
 */
final readonly class StartEventPurchase
{
    /**
     * @param  EventPurchases  $purchases  Opens it.
     * @param  PersonRecords  $people  The person signed in, and their children.
     * @param  PermissionAnswer  $permissions  Whether the person signed in may register each child.
     * @param  TargetLimit  $targets  Counts the email typed.
     * @param  AddressFingerprints  $fingerprints  The one form a typed address is counted by.
     * @param  PurchaseCallers  $callers  The earlier purchase's secret, and the caller's address.
     * @param  Purchases  $records  The earlier purchase named.
     * @param  RefusedCredentialLimit  $refused  Counts an earlier purchase named that does not exist.
     * @param  EventWalkInCodes  $walkInCodes  The event walk-in code sent, its secret proven.
     */
    public function __construct(
        private EventPurchases $purchases,
        private PersonRecords $people,
        private PermissionAnswer $permissions,
        private TargetLimit $targets,
        private AddressFingerprints $fingerprints,
        private PurchaseCallers $callers,
        private Purchases $records,
        private RefusedCredentialLimit $refused,
        private EventWalkInCodes $walkInCodes,
    ) {}

    /**
     * Open it.
     *
     * @param  StartEventPurchaseRequest  $request  Who buys, and for whom.
     * @param  Event  $eventId  The event the path names.
     * @return PurchaseStarted|Refusal A refusal: `notFound` for a draft or a private event;
     *                                 `unknownReference` for a child the caller may not register; `malformed` for what a caller
     *                                 signed in sends that is on record, or what one nobody signed in
     *                                 leaves out, or an earlier purchase of another event; `notFound` too
     *                                 for an earlier purchase named with a secret not its own;
     *                                 `paymentUnderWay` while an earlier purchase's charge is not settled; `overLimit` past the count of the email typed, the free
     *                                 seats for one address or the open purchases; `registrationNotHere`,
     *                                 `eventCanceled`, `eventEnded`, `registrationClosed`,
     *                                 `audienceExcludes`, `ageLineExcludes`, `guardianNeeded`, `certificationRequired`,
     *                                 `agreementNeeded` for a waiver that is not set up,
     *                                 `alreadyRegistered` for a signed-in caller's own people, `eventFull`,
     *                                 `walkInCodeRefused` for an event walk-in code that does not let the
     *                                 buyer in, and `overLimit` past the caller's refused credentials,
     *                                 `priceUnavailable` and `currencyRefused`.
     */
    public function __invoke(StartEventPurchaseRequest $request, Event $eventId): PurchaseStarted|Refusal
    {
        if ($eventId->published_at === null || $eventId->private) {
            return StandardRefusals::notFound();
        }
        $caller = Caller::of($request);
        $signedIn = $caller->signedInPersonId();
        $buyer = $signedIn === null ? null : $this->people->find($signedIn->value);
        if ($buyer !== null) {
            $sent = array_values(array_filter(['name', 'email', 'dateOfBirth', 'children', 'replacementFor'], $request->sent(...)));
            if ($sent !== []) {
                return StandardRefusals::malformed(array_fill_keys($sent, 'This is on record already, so it is not sent when signed in.'), 'A signed-in caller sends neither who they are nor children typed: they are on record.');
            }
        } elseif ($request->sent('childIds')) {
            return StandardRefusals::malformed(['childIds' => 'Sign in to register children on record.'], 'Children on record are named only by a signed-in caller.');
        }
        $children = [];
        foreach ($buyer === null ? [] : $request->childIds() as $place => $childId) {
            $child = $this->people->find($childId);
            if ($child === null || $child->id === $buyer?->id || $this->permissions->forRecord($caller, Permission::EventsRegistrationRegister, $child) !== true) {
                return new Refusal(RefusalCode::UnknownReference, 'That child is not one you can register.', 'A child names a person the caller is not the guardian of.', ["childIds.{$place}" => 'Not a child you can register.']);
            }
            $children[] = $child;
        }
        $replacing = $buyer === null ? $request->replacementFor() : null;
        $earlier = $replacing === null ? null : $this->earlier($request, $replacing, $eventId);
        if ($earlier instanceof Refusal) {
            return $earlier;
        }
        $email = $request->email();
        if ($buyer === null && $email !== null) {
            $over = $this->targets->limitTarget(RateLimitClass::PublicWriting, RateLimitTarget::typedAddress($email, $this->fingerprints));
            if ($over !== null) {
                return $over->refusal;
            }
        }
        $sent = $request->walkInCode();
        $code = $sent === null ? null : $this->walkInCodes->sent($sent->id, $sent->secret, AddressFacts::of($request)->callerAddress());
        if ($code instanceof Refusal) {
            return $code;
        }
        $started = $this->purchases->start(new EventPurchaseAsk(
            $eventId,
            $buyer,
            $request->attends(),
            $children,
            $buyer === null ? $request->name() : null,
            $buyer === null ? $email : null,
            $request->dateOfBirth(),
            $request->children(),
            AddressFacts::of($request)->callerAddress(),
            $request->guestCount(),
            $earlier,
            walkInCode: $code,
        ));

        return $started instanceof Refusal ? $started : PurchaseStarted::of($started);
    }

    /**
     * The earlier purchase the caller named, once its secret is proven and it is shown to be of this event.
     *
     * @param  StartEventPurchaseRequest  $request  The call.
     * @param  PurchaseReplacement  $replacing  What was sent.
     * @param  Event  $event  The event bought from now.
     * @return Purchase|Refusal A refusal with code `notFound` for a purchase that does not exist or a secret
     *                          not its own, each counted; `overLimit` past the caller's refused
     *                          credentials; `malformed` for a purchase of anything but seats at this event.
     */
    private function earlier(StartEventPurchaseRequest $request, PurchaseReplacement $replacing, Event $event): Purchase|Refusal
    {
        $purchase = $this->records->find($replacing->purchaseId);
        if ($purchase === null) {
            return $this->refused->refusedCredential($this->callers->addressOf($request)) === null ? StandardRefusals::notFound() : StandardRefusals::overLimit();
        }
        $proven = $this->callers->proven($request, $purchase, $replacing->secret);
        if ($proven instanceof Refusal) {
            return $proven;
        }
        if ($purchase->type !== PurchaseType::EventRegistration || $purchase->subject_type !== PurchaseSubjectType::Event || $purchase->subject_reference !== $event->public_id) {
            return StandardRefusals::malformed(['replacementFor.purchaseId' => 'That purchase is not of seats at this event, so it is not replaced.'], 'The purchase replaced is not a purchase of seats at the event the path names.');
        }

        return $purchase;
    }
}
