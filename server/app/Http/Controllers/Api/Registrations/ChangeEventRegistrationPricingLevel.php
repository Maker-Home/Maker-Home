<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Registrations;

use App\Http\Requests\Registrations\ChangeRegistrationPricingLevelRequest;
use App\Http\Resources\Memberships\Money;
use App\Http\Resources\Purchases\PurchaseStarted;
use App\Http\Resources\Registrations\RegistrationPricingLevelChange;
use App\Models\Registrations\Registration;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\Registrations\PricingLevelChanges;
use App\Services\Registrations\RegistrationAnswers;
use App\Support\Api\AddressFacts;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Change the pricing level of a registration for an event (docs/design.md EVT-44): to another level the
 * event offers that is not sold out. A person changes their own, their child's, or one they registered and
 * paid for, until the number of hours before the event's first meeting that the event sets, and not where it
 * sets none; an admin who manages events changes any, and an instructor of the class one of a person on their
 * roster, until the event's attendance is submitted. An integration key given the permission changes any as
 * an admin does.
 *
 * The new level is priced as it would be for the person today, the seat and the materials fee each against
 * what the registration's lines of that type stand at, and a discount code the registration was priced with
 * is worked again on the new prices (PAY-17). Where it costs the same, it changes at once. Where it costs
 * less, it changes at once and the difference is given back as a cancel gives back: to the method that paid,
 * and as credit the payer can spend at once where it cannot go back. Where it costs more, nothing changes
 * yet: the answer is a purchase of the difference, which the registration's payer pays as a registration's
 * own purchase is paid (PAY-24), and the registration takes the new level in the transaction that completes
 * it; the purchase holds a seat of the new level's number while it is open. Nobody ever owes for a change.
 * A change made by an admin or an instructor tells the person, naming who made it. It is refused while a
 * payment for the registration is going through, and without an `Idempotency-Key`.
 */
final readonly class ChangeEventRegistrationPricingLevel
{
    /**
     * @param  PricingLevelChanges  $changes  Changes it.
     * @param  RegistrationAnswers  $answers  The registration as it stands, and whether the caller changes it as an admin or an instructor.
     * @param  ActedByCaller  $actors  Who changes it: the caller's person, or an integration key.
     */
    public function __construct(
        private PricingLevelChanges $changes,
        private RegistrationAnswers $answers,
        private ActedByCaller $actors,
    ) {}

    /**
     * Change it.
     *
     * @param  ChangeRegistrationPricingLevelRequest  $request  The level it changes to.
     * @param  Registration  $eventRegistrationId  The registration the path names.
     * @return RegistrationPricingLevelChange|Refusal A refusal: `registrationNotValid` for one canceled;
     *                                                `eventCanceled`; `pricingLevelChangeNotAllowed` where
     *                                                the event offers one level, or lets no person change
     *                                                it; `pricingLevelChangeClosed` for a person after the
     *                                                time; `attendanceSubmitted` for an admin or an
     *                                                instructor once attendance is submitted;
     *                                                `unknownReference` for a level not offered; `malformed`
     *                                                for the level it holds; `pricingLevelSoldOut`;
     *                                                `paymentUnderWay`; what the price quote, the refunds
     *                                                part and the purchases part refuse.
     */
    public function __invoke(ChangeRegistrationPricingLevelRequest $request, Registration $eventRegistrationId): RegistrationPricingLevelChange|Refusal
    {
        $caller = Caller::of($request);
        $by = $this->actors->of($caller);
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        // A key reaches no registration as its person or an instructor, so it changes it as an admin.
        $byStaff = $by->isKey() || $this->answers->changesAsStaff($caller, $eventRegistrationId);
        $changed = $this->changes->change($eventRegistrationId, $request->pricingLevelId(), $by, $byStaff, $by->person, AddressFacts::of($request)->callerAddress());
        if ($changed instanceof Refusal) {
            return $changed;
        }

        return new RegistrationPricingLevelChange(
            $this->answers->read($changed->registration, $caller),
            $changed->givenBack === null ? null : Money::of($changed->givenBack),
            $changed->heldAsCredit === null ? null : Money::of($changed->heldAsCredit),
            $changed->purchase === null ? null : PurchaseStarted::of($changed->purchase),
        );
    }
}
