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
 * Register for a session (docs/design.md EVT-3, EVT-6, EVT-12, AGE-6): a person registers themselves, or a
 * guardian registers their child, and may register children of theirs along with them in the same call,
 * each taking a seat. The checks run in this order, and the first that refuses says what is missing and how
 * to get it: that people register for the session here and registration is open; that each person is in the
 * audience of a session for members; each person's age line on the day the session starts, a child whose age
 * comes with a guardian coming with one registered in this call; that nobody is registered already; and the seats. A seat is priced at the member's price for a member in
 * good standing or in grace, and at the nonmember's price otherwise.
 *
 * Whether anyone registered has signed what the session asks holds nothing back (AGR-4, AGR-5): the agreements
 * its place requires and those its program asks are signed on their own, by the operation that signs an
 * agreement, before or after registering, and the session's answer about the caller names each as still to
 * sign until they have. Where the place lists none, none is asked, and nobody is refused for it.
 *
 * Where there is something to pay, one invoice is raised to the caller, with a line for each seat and each
 * materials fee, and its charge to the caller's own saved method is ordered at once: the answer is the
 * registrations, awaiting payment, and the charge, not yet settled, which the client reads until it is. The
 * payment confirms them; a charge that fails cancels them and lets their seats go, and the caller is told.
 * With nothing to pay they are confirmed at once. Nobody else's saved method is charged. Of two people
 * wanting the last seat at once, one is registered and the other is refused that the session is full, before
 * any invoice. It is refused without an `Idempotency-Key` (API-4).
 *
 * A person let in at the door sends the walk-in code the instructor's card showed (EVT-40), and
 * registers themselves and the people they name with it, and no guest: it lifts, for each of them,
 * registration that has closed, a session that has started, a full session, a certification the program
 * requires and a session for members, and nothing else. A code that
 * is wrong, of another session or no longer open is refused as one, and a wrong one is written as a refused
 * credential against the caller's address. The registration is confirmed as any is, once paid. A call
 * with a code carries the amount the person was shown, `expectedTotal`, and a saved method is charged
 * only that: where what the call would charge the person registered, the caller or a child, is not that
 * amount to the minor unit, it is refused `priceChanged` with that total, nothing is charged and the code
 * stays open.
 * Without a code the amount is sent too wherever anything is to pay, as the page that registers a member
 * sends the price quote's `amountDue` for everyone it registers, the children and the guests with them,
 * their credit taken off (PAY-32): the call is held to it the same way, refused `priceChanged` with nothing
 * written where it differs, and refused `invalidArgument`, with nothing written, where it is not sent.
 *
 * A person's own registration takes a discount code, `code`, and a donation given once, `donation`
 * (PAY-17, PAY-18). The code is applied to every seat and every materials fee of the call by the code's
 * rules, as a purchase's is, and never to the donation, which is one more line on the same invoice, charged
 * with the seats. A code that cannot be used, or that takes nothing off any line of the call, is one answer,
 * `codeRefused`, in the same words, and nothing is written or charged. A code that does not exist, or that
 * the caller may not use today, is also written as a refused credential against the caller's address. Each
 * refusal is counted once, as a failure of its class by the rate limit step; a caller past the class's
 * failure number is answered `overLimit`, with `Retry-After`, before the code is looked at. The code's use is claimed when the charge is ordered, so of
 * two calls wanting its last use one is refused `codeRefused`. A charge that fails frees the use and leaves
 * nothing owed of the donation. The amount sent with a walk-in code is the total with the code and
 * the donation.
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
        // rule every operation that takes a code follows, and is recorded; one refused later, for taking nothing off the call or
        // for a last use another call took meanwhile, is a real code and is not recorded. Each refusal is
        // counted by the rate limit step alone.
        if ($discountCode !== null && $this->redemptions->isGuess($discountCode, $by, $this->days->today())) {
            $this->failures->recordRefusedCredential($address);

            return DiscountRedemptions::refused();
        }
        $made = $this->registrations->register(new RegistrationAsk($session, $personId, $attendees, $by, guestCount: $request->guestCount(), walkInCode: $code, expectedTotal: $expected, discountCode: $discountCode, donationPriceId: $request->donationPriceId(), donationAmount: $request->donationAmount(), shownTotalRequired: true, pricingLevelIds: $request->pricingLevelIds()));
        if ($made instanceof Refusal) {
            return $made;
        }
        // A personal token its person narrowed pays only where it was given money's changing (API-18); the
        // refusal rolls back the registration with the charge it ordered.
        $unpaid = $made->charge === null ? null : TokenChoice::refusal($caller, Permission::MoneyInvoicePay, true);

        return $unpaid ?? $this->resources->made($made);
    }
}
