<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Registrations;

use App\Contracts\People\PersonRecords;
use App\Contracts\PermissionAnswer;
use App\Contracts\RateLimits\TargetLimit;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\RefusalCode;
use App\Http\Requests\Registrations\StartEventPurchaseRequest;
use App\Http\Resources\Purchases\PurchaseStarted;
use App\Models\Events\Event;
use App\Services\Registrations\EventPurchases;
use App\Services\SignInPages\AddressFingerprints;
use App\Support\Api\AddressFacts;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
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
 * A caller nobody signed in types a name, an email, and the date of birth and the emergency contact where
 * the event asks them, and may register children along with themselves, each a name and a date of birth;
 * a parent who only registers a child says they do not attend. A caller signed in types none of that and
 * names their children on record. The checks of registering run in their order, asked of the people as
 * typed, and the first that refuses says what is missing. Each seat is priced at the member's price for a
 * member in good standing or in grace, and at the nonmember's otherwise, with the materials fee. Of two
 * people wanting the last seat at once, one holds it and the other is refused that the event is full.
 *
 * The answer and its time are the same whatever is on file: no address typed is looked up. The email
 * typed is counted under the one count every message to a typed address shares, and one address is given
 * only a few free seats at one event in a day.
 */
final readonly class StartEventPurchase
{
    /**
     * @param  EventPurchases  $purchases  Opens it.
     * @param  PersonRecords  $people  The person signed in, and their children.
     * @param  PermissionAnswer  $permissions  Whether the person signed in may register each child.
     * @param  TargetLimit  $targets  Counts the email typed.
     * @param  AddressFingerprints  $fingerprints  The one form a typed address is counted by.
     */
    public function __construct(
        private EventPurchases $purchases,
        private PersonRecords $people,
        private PermissionAnswer $permissions,
        private TargetLimit $targets,
        private AddressFingerprints $fingerprints,
    ) {}

    /**
     * Open it.
     *
     * @param  StartEventPurchaseRequest  $request  Who buys, and for whom.
     * @param  Event  $eventId  The event the path names.
     * @return PurchaseStarted|Refusal A refusal: `notFound` for a draft or a private event;
     *                                 `unknownReference` for a child the caller may not register; `malformed` for what a caller
     *                                 signed in sends that is on record, or what one nobody signed in
     *                                 leaves out; `overLimit` past the count of the email typed, the free
     *                                 seats for one address or the open purchases; `registrationNotHere`,
     *                                 `eventCanceled`, `eventEnded`, `registrationClosed`,
     *                                 `audienceExcludes`, `ageLineExcludes`, `guardianNeeded`,
     *                                 `agreementNeeded` for a waiver that is not set up,
     *                                 `alreadyRegistered` for a signed-in caller's own people, `eventFull`,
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
            $sent = array_values(array_filter(['name', 'email', 'dateOfBirth', 'emergencyContact', 'children'], $request->sent(...)));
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
        $email = $request->email();
        if ($buyer === null && $email !== null) {
            $over = $this->targets->limitTarget(RateLimitClass::PublicWriting, RateLimitTarget::typedAddress($email, $this->fingerprints));
            if ($over !== null) {
                return $over->refusal;
            }
        }
        $started = $this->purchases->start(new EventPurchaseAsk(
            $eventId,
            $buyer,
            $request->attends(),
            $children,
            $buyer === null ? $request->name() : null,
            $buyer === null ? $email : null,
            $request->dateOfBirth(),
            $request->emergencyContact(),
            $request->children(),
            AddressFacts::of($request)->callerAddress(),
            $request->guestCount(),
        ));

        return $started instanceof Refusal ? $started : PurchaseStarted::of($started);
    }
}
