<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Registrations;

use App\Contracts\Authorizer;
use App\Contracts\People\PersonRepository;
use App\Contracts\RateLimits\FailureLimit;
use App\Enums\Catalogue\Permission;
use App\Enums\Sessions\SessionState;
use App\Http\Middleware\ResolveInputIds;
use App\Http\Requests\Registrations\RegisterForSessionRequest;
use App\Http\Resources\Registrations\RegistrationsMade;
use App\Models\People\Person;
use App\Models\Sessions\Session;
use App\Services\Memberships\MembershipDays;
use App\Services\Pricing\DiscountRedemptions;
use App\Services\Registrations\RegistrationResources;
use App\Services\Registrations\Registrations;
use App\Services\Registrations\WalkInCodes;
use App\Support\Api\AddressDetails;
use App\Support\Api\Caller;
use App\Support\Api\InputRecords;
use App\Support\Api\StandardRefusals;
use App\Support\Api\TokenChoice;
use App\Support\Refusal;
use App\Support\Registrations\RegistrationAsk;

/**
 * Register for a session (EVT-3, EVT-6, EVT-12, AGE-6, PAY-17, PAY-18, EVT-40): a person's own registration
 * takes a discount code, `code`, and a donation given once, `donation`.
 *
 * A person registers themselves, or a guardian their child, with children of theirs in the same call, each
 * taking a seat. The checks run in this order, and the first that refuses says what is missing and how to
 * get it: that people register for the session here and registration is open, the audience of a session for
 * members, each person's age line on the day the session starts (a child whose age comes with a guardian
 * coming with one registered in this call), that nobody is registered already, and the seats; of two people
 * wanting the last seat, one is refused that the session is full before any invoice. What the session asks
 * to be signed holds nothing back (AGR-4, AGR-5). A seat is priced at the member's price for a member in
 * good standing or in grace, and at the nonmember's otherwise. Where there is something to pay, one invoice
 * is raised to the caller, with a line for each seat, each materials fee and the donation, and its charge to
 * the caller's own saved method, never anyone else's, is ordered at once: the answer is the registrations,
 * awaiting payment, and the charge, still to settle, which the client reads until it is; the payment
 * confirms them; a charge that fails cancels them, frees a discount code's use, lets their seats go and
 * leaves nothing owed of the donation, and the caller is told; with nothing to pay they are confirmed at
 * once. The amount the caller was shown, `expectedTotal`, the
 * price quote's `amountDue` for everyone registered with their credit taken off (PAY-32), is sent wherever
 * anything is to pay and always with a walk-in code: where what would be charged differs to the minor unit
 * the call is refused `priceChanged` with that total, and where it is not sent `invalidArgument`, nothing
 * written either way. A walk-in code (EVT-40) registers the person and the people they name, no guest, and
 * lifts for each of them registration closed, a session started, a full session, a certification required
 * and a session for members; one wrong, of another session or closed is refused `walkInCodeRefused`, and a
 * wrong one is written as a refused credential against the caller's address. A discount code, `code`, is
 * applied to every seat and materials fee by its rules and never to the donation; one that cannot be used
 * or takes nothing off is refused `codeRefused` in one set of words, and one that does not exist or that
 * the caller may not use today is written as a refused credential too; its use is claimed when the charge
 * is ordered, so of two calls wanting its last use one is refused. Each refusal counts once as a failure of
 * its class by the rate limit step, and past the number the caller is answered `overLimit` with
 * `Retry-After` before the code is looked at. It is refused without an `Idempotency-Key` (API-4).
 */
final readonly class RegisterForSession
{
    /**
     * @param  PersonRepository  $people  The caller and the other people named.
     * @param  Authorizer  $permissions  Whether the caller may register each other person named.
     * @param  Registrations  $registrations  Registers them.
     * @param  RegistrationResources  $resources  The answer.
     * @param  WalkInCodes  $walkInCodes  The walk-in code sent, its secret proven.
     * @param  FailureLimit  $failures  Records each refused discount code against the caller's address.
     * @param  DiscountRedemptions  $redemptions  Whether a code sent exists and may be used by the caller today.
     * @param  MembershipDays  $days  Today.
     */
    public function __construct(
        private PersonRepository $people,
        private Authorizer $permissions,
        private Registrations $registrations,
        private RegistrationResources $resources,
        private WalkInCodes $walkInCodes,
        private FailureLimit $failures,
        private DiscountRedemptions $redemptions,
        private MembershipDays $days,
    ) {}

    /**
     * Register.
     *
     * @param  RegisterForSessionRequest  $request  The session and the other people named.
     * @param  Person  $personId  The person registered.
     * @return RegistrationsMade|Refusal A refusal: `unknownReference` naming `sessionId` for a session that is not
     *                                   published, or `attendeeIds` for a child the caller may not register;
     *                                   `registrationNotHere`, `sessionCanceled`, `sessionEnded`,
     *                                   `registrationClosed`, `audienceExcludes`, `ageLineExcludes`,
     *                                   `guardianNeeded`, `certificationRequired`,
     *                                   `alreadyRegistered` and `sessionFull`, each in its own words;
     *                                   `walkInCodeRefused` for a walk-in code that does not let
     *                                   the person in, and `invalidArgument` for one sent with a guest, or
     *                                   without `expectedTotal`, and for a call without it
     *                                   that has anything to pay; `priceChanged` where what would be charged is not
     *                                   `expectedTotal`; what
     *                                   the price quote, the ledger and the charger refuse, `noSavedMethod`
     *                                   among them; `codeRefused` for a discount code that cannot be used;
     *                                   what the donation's offer refuses: `unavailable`,
     *                                   `unknownReference` naming `donation.itemPriceId`, `invalidArgument`
     *                                   naming `donation.amount`, `currencyRefused`.
     */
    public function __invoke(RegisterForSessionRequest $request, Person $personId): RegistrationsMade|Refusal
    {
        $caller = Caller::of($request);
        $by = $caller->personId === null ? null : $this->people->find($caller->personId->value);
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $named = InputRecords::of($request);
        $session = $named->one('sessionId', Session::class);
        if ($session === null || in_array($session->state(), [SessionState::Draft, SessionState::Private], true)) {
            return ResolveInputIds::unknown('sessionId');
        }
        $attendees = [];
        foreach (array_keys($request->attendeeIds()) as $place) {
            $attendee = $named->one("attendeeIds.{$place}", Person::class);
            if ($attendee === null || $attendee->id === $personId->id || $this->permissions->checkRecord($caller, Permission::EventsRegistrationMineCreate, $attendee) !== true) {
                return ResolveInputIds::unknown("attendeeIds.{$place}");
            }
            $attendees[] = $attendee;
        }
        $sent = $request->walkInCode();
        $expected = $request->expectedTotal();
        if ($sent !== null && $expected === null) {
            return StandardRefusals::invalidArgument([RegisterForSessionRequest::EXPECTED_TOTAL => 'The amount you were shown is needed with a walk-in code.'], 'A call with walkInCode carries expectedTotal, the amount the code\'s read gave.');
        }
        $address = AddressDetails::of($request)->callerAddress();
        $code = $sent === null ? null : $this->walkInCodes->sent($sent->id, $sent->secret, $address);
        if ($code instanceof Refusal) {
            return $code;
        }
        $discountCode = $request->discountCode();
        // A guess is a code that does not exist or that the caller may not use today, judged by the one
        // rule every operation that takes a code follows, and is recorded; one refused later, for taking
        // nothing off the call or for a last use another call took meanwhile, is a real code and is not
        // recorded. Each refusal is counted by the rate limit step alone.
        if ($discountCode !== null && $this->redemptions->isGuess($discountCode, $by, $this->days->today())) {
            $this->failures->recordRefusedCredential($address);

            return DiscountRedemptions::refused();
        }
        $made = $this->registrations->register(new RegistrationAsk($session, $personId, $attendees, $by, guestCount: $request->guestCount(), walkInCode: $code, expectedTotal: $expected, discountCode: $discountCode, donationPriceId: $request->donationPriceId(), donationAmount: $request->donationAmount(), shownTotalRequired: true, pricingLevelIds: $request->pricingLevelIds()));
        if ($made instanceof Refusal) {
            return $made;
        }
        // A personal token its person narrowed pays only if its narrowing gives money's changing (API-18);
        // the refusal rolls back the registration with the charge it ordered.
        $unpaid = $made->charge === null ? null : TokenChoice::refusal($caller, Permission::MoneyInvoicePay, true);

        return $unpaid ?? $this->resources->made($made);
    }
}
