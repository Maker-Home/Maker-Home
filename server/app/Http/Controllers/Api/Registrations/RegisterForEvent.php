<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Registrations;

use App\Contracts\People\PersonRecords;
use App\Contracts\PermissionAnswer;
use App\Contracts\RateLimits\RefusedCredentialLimit;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Events\EventState;
use App\Http\Requests\Registrations\RegisterForEventRequest;
use App\Http\Resources\Registrations\RegistrationsMade;
use App\Models\People\Person;
use App\Services\Events\EventBook;
use App\Services\Memberships\MembershipDays;
use App\Services\Pricing\DiscountRedemptions;
use App\Services\Registrations\EventWalkInCodes;
use App\Services\Registrations\RegistrationAnswers;
use App\Services\Registrations\Registrations;
use App\Support\Api\AddressFacts;
use App\Support\Api\Caller;
use App\Support\Api\RefusalResponse;
use App\Support\Api\StandardRefusals;
use App\Support\Api\TokenChoice;
use App\Support\Refusal;
use App\Support\Registrations\RegistrationAsk;

/**
 * Register for an event (docs/design.md EVT-3, EVT-6, EVT-12, AGE-6): a person registers themselves, or a
 * guardian registers their child, and may register children of theirs along with them in the same call,
 * each taking a seat. The checks run in this order, and the first that refuses says what is missing and how
 * to get it: that people register for the event here and registration is open; that each person is in the
 * audience of an event for members; each person's age line on the day the event starts, a child whose age
 * comes with a guardian coming with one registered in this call; that the waiver the event asks is set up;
 * that nobody is registered already; and the seats. A seat is priced at the member's price for a member in
 * good standing or in grace, and at the nonmember's price otherwise.
 *
 * Whether anyone registered has signed the waiver holds nothing back (AGR-5): it is signed on its own, by
 * the operation that signs an agreement, before or after registering, and the event's answer about the
 * caller names it as still to sign until they have.
 *
 * Where there is something to pay, one invoice is raised to the caller, with a line for each seat and each
 * materials fee, and its charge to the caller's own saved method is ordered at once: the answer is the
 * registrations, awaiting payment, and the charge, not yet settled, which the client reads until it is. The
 * payment confirms them; a charge that fails cancels them and lets their seats go, and the caller is told.
 * With nothing to pay they are confirmed at once. Nobody else's saved method is charged. Of two people
 * wanting the last seat at once, one is registered and the other is refused that the event is full, before
 * any invoice. It is refused without an `Idempotency-Key` (API-4).
 *
 * A person let in at the door sends the event walk-in code the instructor's card showed (EVT-40), and
 * registers themselves alone with it: it lifts registration that has closed, an event that has started, a
 * full event, a certification the course requires and an event for members, and nothing else. A code that
 * is wrong, of another event or no longer open is refused as one, and a wrong one is counted against the
 * caller's address as a refused credential. The registration is confirmed as any is, once paid. A call
 * with a code carries the amount the person was shown, `expectedTotal`, and a saved method is charged
 * only that: where what the call would charge the person registered, the caller or a child, is not that
 * amount to the minor unit, it is refused `priceChanged` with that total, nothing is charged and the code
 * stays open.
 * Without a code the amount is not sent.
 *
 * A person's own registration takes a discount code, `code`, and a donation given once, `donation`
 * (PAY-17, PAY-18). The code is applied to every seat and every materials fee of the call by the code's
 * rules, as a purchase's is, and never to the donation, which is one more line on the same invoice, charged
 * with the seats. A code that cannot be used, or that takes nothing off any line of the call, is one answer,
 * `codeRefused`, in the same words, and nothing is written or charged. A code that does not exist, or that
 * the caller may not use today, is counted against the caller's address as a refused credential; an address past its number of those is answered `overLimit`, with
 * `Retry-After`, before the code is looked at. The code's use is claimed when the charge is ordered, so of
 * two calls wanting its last use one is refused `codeRefused`. A charge that fails frees the use and leaves
 * nothing owed of the donation. The amount sent with an event walk-in code is the total with the code and
 * the donation.
 */
final readonly class RegisterForEvent
{
    /**
     * @param  EventBook  $events  The event.
     * @param  PersonRecords  $people  The caller and the children.
     * @param  PermissionAnswer  $permissions  Whether the caller may register each child.
     * @param  Registrations  $registrations  Registers them.
     * @param  RegistrationAnswers  $answers  The answer.
     * @param  EventWalkInCodes  $walkInCodes  The event walk-in code sent, its secret proven.
     * @param  RefusedCredentialLimit  $guesses  Counts each refused discount code against the caller's address.
     * @param  DiscountRedemptions  $redemptions  Whether a code sent exists and may be used by the caller today.
     * @param  MembershipDays  $days  Today.
     */
    public function __construct(
        private EventBook $events,
        private PersonRecords $people,
        private PermissionAnswer $permissions,
        private Registrations $registrations,
        private RegistrationAnswers $answers,
        private EventWalkInCodes $walkInCodes,
        private RefusedCredentialLimit $guesses,
        private DiscountRedemptions $redemptions,
        private MembershipDays $days,
    ) {}

    /**
     * Register.
     *
     * @param  RegisterForEventRequest  $request  The event and the children.
     * @param  Person  $personId  The person registered.
     * @return RegistrationsMade|RefusalResponse|Refusal A refusal: `unknownReference` naming `eventId` for an event that is not
     *                                                   published, or `childIds` for a child the caller may not register;
     *                                                   `registrationNotHere`, `eventCanceled`, `eventEnded`,
     *                                                   `registrationClosed`, `audienceExcludes`, `ageLineExcludes`,
     *                                                   `guardianNeeded`, `certificationRequired`, `agreementNeeded` for a waiver that is not set
     *                                                   up, `alreadyRegistered` and `eventFull`, each in its own words;
     *                                                   `walkInCodeRefused` for an event walk-in code that does not let
     *                                                   the person in, and `malformed` for one sent with a child or a
     *                                                   guest, or without `expectedTotal`, or for `expectedTotal` sent
     *                                                   without a code; `priceChanged` where what would be charged is not
     *                                                   `expectedTotal`; `overLimit` past the caller's refused credentials; what
     *                                                   the price quote, the ledger and the charger refuse, `noSavedMethod`
     *                                                   among them; `codeRefused` for a discount code that cannot be used;
     *                                                   what the donation's offer refuses: `unavailable`,
     *                                                   `unknownReference` naming `donation.itemPriceId`, `malformed`
     *                                                   naming `donation.amount`, `currencyRefused`.
     */
    public function __invoke(RegisterForEventRequest $request, Person $personId): RegistrationsMade|RefusalResponse|Refusal
    {
        $caller = Caller::of($request);
        $by = $caller->personId === null ? null : $this->people->find($caller->personId->value);
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $event = $this->events->find($request->eventId());
        if ($event === null || in_array($event->state(), [EventState::Draft, EventState::Private], true)) {
            return new Refusal(RefusalCode::UnknownReference, 'That event is not on the calendar.', 'eventId names no published event.', ['eventId' => 'No such event.']);
        }
        $children = [];
        foreach ($request->childIds() as $place => $childId) {
            $child = $this->people->find($childId);
            if ($child === null || $child->id === $personId->id || $this->permissions->forRecord($caller, Permission::EventsRegistrationRegister, $child) !== true) {
                return new Refusal(RefusalCode::UnknownReference, 'That child is not one you can register.', 'A child names a person the caller is not the guardian of.', ["childIds.{$place}" => 'Not a child you can register.']);
            }
            $children[] = $child;
        }
        $sent = $request->walkInCode();
        $expected = $request->expectedTotal();
        if (($sent === null) !== ($expected === null)) {
            return $sent === null
                ? StandardRefusals::malformed([RegisterForEventRequest::EXPECTED_TOTAL => 'Sent only with an event walk-in code.'], 'expectedTotal is sent with walkInCode alone.')
                : StandardRefusals::malformed([RegisterForEventRequest::EXPECTED_TOTAL => 'The amount you were shown is needed with an event walk-in code.'], 'A call with walkInCode carries expectedTotal, the amount the code\'s read gave.');
        }
        $address = AddressFacts::of($request)->callerAddress();
        $code = $sent === null ? null : $this->walkInCodes->sent($sent->id, $sent->secret, $address);
        if ($code instanceof Refusal) {
            return $code;
        }
        $discountCode = $request->discountCode();
        // A discount code is a guess at a secret (SEC-7): an address past its number is not let try one more.
        $overLimit = $discountCode === null ? null : $this->guesses->overLimit($address);
        if ($overLimit !== null) {
            return $overLimit;
        }
        // A guess is a code that does not exist or that the caller may not use today, judged by the one
        // judge of a code's limits; one refused later, for taking nothing off the call or for a last use
        // another call took meanwhile, is a real code and is not counted.
        if ($discountCode !== null && ! $this->redemptions->usable($this->redemptions->findByCode($discountCode), $by, $this->days->today())) {
            return $this->guesses->refusedCredential($address) ?? DiscountRedemptions::refused();
        }
        $made = $this->registrations->register(new RegistrationAsk($event, $personId, $children, $by, guestCount: $request->guestCount(), walkInCode: $code, expectedTotal: $expected, discountCode: $discountCode, donationPriceId: $request->donationPriceId(), donationAmount: $request->donationAmount()));
        if ($made instanceof Refusal) {
            return $made;
        }
        // A personal token its person narrowed pays only where it was given money's changing (API-18); the
        // refusal rolls back the registration with the charge it ordered.
        $unpaid = $made->charge === null ? null : TokenChoice::refusal($caller, Permission::MoneyInvoicePay, true);

        return $unpaid ?? $this->answers->made($made);
    }
}
