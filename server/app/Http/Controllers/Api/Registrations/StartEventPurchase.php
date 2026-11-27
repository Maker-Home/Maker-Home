<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Registrations;

use App\Contracts\People\PersonRecords;
use App\Contracts\PermissionAnswer;
use App\Contracts\RateLimits\FailureLimit;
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
use App\Services\Events\EventAudiences;
use App\Services\Permissions\RecordPermissions;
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
use App\Support\Registrations\RegistrationAsk;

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
 * names the other people on record they register. The checks of registering run in their order, asked of the people as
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
 * The event is judged first, as its read judges it: a caller who does not read every event is refused a
 * draft or a private event naming `events.event.view`, and one who
 * reads every event is answered that a draft or a private event is not found, since no seat of it is sold.
 *
 * The email typed is looked up for one thing alone: an address on file for a person blocked from
 * registering is refused in words that give no reason, and an email to it says why and until when
 * (EVT-4, EVT-21). Every other answer is the same whatever is on file. The email typed is counted under
 * the one count every message to a typed address shares, and one address is given only a few free seats
 * at one event in a day.
 *
 * A person let in at the door sends the event walk-in code the instructor's card showed (EVT-40), and buys
 * the seats of the buyer where they attend and of the people they name with it, signed in or not, and
 * no guest: it lifts, for each of them, registration that has closed, an event that has started, a full
 * event, a certification the course requires and an event for members, and the bounds on the seats of one
 * address are not asked. A code that is wrong, of another event or no longer open is
 * refused as one, and a wrong one is written as a refused credential against the caller's address and
 * counted once, as a failure of the class by the rate limit step. A wrong secret of an earlier purchase
 * named is the same.
 */
final readonly class StartEventPurchase
{
    /**
     * @param  EventPurchases  $purchases  Opens it.
     * @param  PersonRecords  $people  The person signed in, and the other people they name.
     * @param  PermissionAnswer  $permissions  Whether the person signed in may register each child.
     * @param  TargetLimit  $targets  Counts the email typed.
     * @param  AddressFingerprints  $fingerprints  The one form a typed address is counted by.
     * @param  PurchaseCallers  $callers  The earlier purchase's secret, and the caller's address.
     * @param  Purchases  $records  The earlier purchase named.
     * @param  FailureLimit  $failures  Records an earlier purchase named that does not exist.
     * @param  EventWalkInCodes  $walkInCodes  The event walk-in code sent, its secret proven.
     * @param  EventAudiences  $audiences  Whether the caller reads every event, as the event's read asks it.
     */
    public function __construct(
        private EventPurchases $purchases,
        private PersonRecords $people,
        private PermissionAnswer $permissions,
        private TargetLimit $targets,
        private AddressFingerprints $fingerprints,
        private PurchaseCallers $callers,
        private Purchases $records,
        private FailureLimit $failures,
        private EventWalkInCodes $walkInCodes,
        private EventAudiences $audiences,
    ) {}

    /**
     * Open it.
     *
     * @param  StartEventPurchaseRequest  $request  Who buys, and for whom.
     * @param  Event  $eventId  The event the path names.
     * @return PurchaseStarted|Refusal A refusal: `permissionMissing` naming `events.event.view` for a draft or a
     *                                 private event, to a caller who does not read every event, and
     *                                 `notFound` for it to one who does;
     *                                 `unknownReference` for a child the caller may not register; `malformed` for what a caller
     *                                 signed in sends that is on record, or what one nobody signed in
     *                                 leaves out, or an earlier purchase of another event; `notFound` too
     *                                 for an earlier purchase named with a secret not its own;
     *                                 `paymentUnderWay` while an earlier purchase's charge is not settled; `overLimit` past the count of the email typed, the free
     *                                 seats for one address or the open purchases; `registrationNotHere`,
     *                                 `eventCanceled`, `eventEnded`, `registrationClosed`,
     *                                 `audienceExcludes`, `ageLineExcludes`, `guardianNeeded`, `certificationRequired`,
     *                                 `alreadyRegistered` for a signed-in caller's own people, `eventFull`,
     *                                 `walkInCodeRefused` for an event walk-in code that does not let the
     *                                 buyer in, `priceUnavailable` and `currencyRefused`.
     */
    public function __invoke(StartEventPurchaseRequest $request, Event $eventId): PurchaseStarted|Refusal
    {
        $caller = Caller::of($request);
        if ($eventId->published_at === null || $eventId->private) {
            return $this->audiences->readsEveryEvent($caller) ? StandardRefusals::notFound() : RecordPermissions::notPermitted($request, Permission::EventsEventView);
        }
        $signedIn = $caller->signedInPersonId();
        $buyer = $signedIn === null ? null : $this->people->find($signedIn->value);
        if ($buyer !== null) {
            $sent = array_values(array_filter(['name', 'email', 'dateOfBirth', 'children', 'replacementFor'], $request->sent(...)));
            if ($sent !== []) {
                return StandardRefusals::malformed(array_fill_keys($sent, 'This is on record already, so it is not sent when signed in.'), 'A signed-in caller sends neither who they are nor children typed: they are on record.');
            }
        } elseif ($request->sent('attendeeIds')) {
            return StandardRefusals::malformed(['attendeeIds' => 'Sign in to register people on your family account.'], 'People on record are named only by a signed-in caller.');
        }
        $attendees = [];
        foreach ($buyer === null ? [] : $request->attendeeIds() as $place => $attendeeId) {
            $attendee = $this->people->find($attendeeId);
            if ($attendee === null || $attendee->id === $buyer?->id || $this->permissions->forRecord($caller, Permission::EventsEventRegistrationMineCreate, $attendee) !== true) {
                return new Refusal(RefusalCode::UnknownReference, RegistrationAsk::ATTENDEE_NOT_YOURS, 'An id of attendeeIds names nobody the caller may register: no person, the path\'s person, or a person the permission function gives the caller no relationship to that registers.', ["attendeeIds.{$place}" => RegistrationAsk::ATTENDEE_NOT_YOURS]);
            }
            $attendees[] = $attendee;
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
            $attendees,
            $buyer === null ? $request->name() : null,
            $buyer === null ? $email : null,
            $request->dateOfBirth(),
            $request->children(),
            AddressFacts::of($request)->callerAddress(),
            $request->guestCount(),
            $earlier,
            walkInCode: $code,
            pricingLevelIds: $request->pricingLevelIds(),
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
     *                          not its own, each recorded; `malformed` for a purchase of anything but
     *                          seats at this event.
     */
    private function earlier(StartEventPurchaseRequest $request, PurchaseReplacement $replacing, Event $event): Purchase|Refusal
    {
        $purchase = $this->records->find($replacing->purchaseId);
        if ($purchase === null) {
            $this->failures->recordRefusedCredential($this->callers->addressOf($request));

            return StandardRefusals::notFound();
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
