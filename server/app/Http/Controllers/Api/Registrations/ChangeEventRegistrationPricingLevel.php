<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Registrations;

use App\Contracts\Authorizer;
use App\Contracts\ReauthenticationVerifier;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Ledger\InvoiceLineType;
use App\Http\Requests\Registrations\ChangeRegistrationPricingLevelRequest;
use App\Http\Resources\Memberships\Money;
use App\Http\Resources\Payments\PaymentsCharge;
use App\Http\Resources\Purchases\PurchaseStarted;
use App\Http\Resources\Registrations\RegistrationPricingLevelChange;
use App\Models\Registrations\Registration;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\Payments\ChargeMatters;
use App\Services\Payments\PaymentsReader;
use App\Services\Registrations\PricingLevelChangeRules;
use App\Services\Registrations\PricingLevelChanges;
use App\Services\Registrations\RegistrationReader;
use App\Services\Registrations\RegistrationResources;
use App\Support\ActedBy;
use App\Support\Api\AddressDetails;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Api\TokenChoice;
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
 * yet. Where the call sends the amount the caller was shown, `expectedTotal`, the difference is charged to
 * the payer's saved method at once, as a registration is (EVT-3): it is invoiced to the payer, their credit
 * spent on it first, and the answer carries the charge, not yet settled, which the client reads until it is;
 * the registration takes the new level when the charge succeeds, and a charge that fails voids the invoice
 * and leaves the registration at its level. The new level's number is held while the charge is not settled.
 * The payer charges their own method with no reauthentication; anyone else, an admin or an integration key,
 * also holds the permission to charge any invoice and the permission of the class's matter, and has given a
 * recent reauthentication, as an admin's charge of an invoice asks (PAY-19). Where the call sends no amount,
 * the answer is a purchase of the difference, which the registration's payer pays as a registration's own
 * purchase is paid (PAY-24), and the registration takes the new level in the transaction that completes it;
 * the purchase holds a seat of the new level's number while it is open. Nobody ever owes for a change.
 * A change made by an admin or an instructor tells the person, naming who made it. It is refused while a
 * payment for the registration is going through, and without an `Idempotency-Key`.
 */
final readonly class ChangeEventRegistrationPricingLevel
{
    /** The operation, as the contract names it, which a recent reauthentication is asked for. */
    private const string OPERATION_ID = 'changeEventRegistrationPricingLevel';

    /**
     * @param  PricingLevelChanges  $changes  Changes it.
     * @param  RegistrationResources  $resources  The registration as it stands, and whether the caller changes it as an admin or an instructor.
     * @param  ActedByCaller  $actors  Who changes it: the caller's person, or an integration key.
     * @param  PricingLevelChangeRules  $rules  Who pays the registration.
     * @param  RegistrationReader  $reader  The registration's lines.
     * @param  Authorizer  $permissions  Whether a caller who is not the payer may charge any invoice.
     * @param  ChargeMatters  $matters  Whether that caller may charge for a class.
     * @param  ReauthenticationVerifier  $reauthentications  Whether that caller gave a recent reauthentication.
     * @param  PaymentsReader  $payments  The charge ordered, for the answer.
     */
    public function __construct(
        private PricingLevelChanges $changes,
        private RegistrationResources $resources,
        private ActedByCaller $actors,
        private PricingLevelChangeRules $rules,
        private RegistrationReader $reader,
        private Authorizer $permissions,
        private ChargeMatters $matters,
        private ReauthenticationVerifier $reauthentications,
        private PaymentsReader $payments,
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
     *                                                `unknownReference` for a level not offered; `invalidArgument`
     *                                                for the level it holds; `pricingLevelSoldOut`;
     *                                                `paymentUnderWay`; `priceChanged` where what the
     *                                                saved method would be charged is not expectedTotal;
     *                                                `permissionMissing` for a caller who is not the payer
     *                                                and may not charge the payer's saved method, and
     *                                                `reauthenticationNeeded` for one with no recent
     *                                                reauthentication; what the price quote, the refunds
     *                                                part, the purchases part, the ledger and the charger
     *                                                refuse, `noSavedMethod` among them.
     */
    public function __invoke(ChangeRegistrationPricingLevelRequest $request, Registration $eventRegistrationId): RegistrationPricingLevelChange|Refusal
    {
        $caller = Caller::of($request);
        $by = $this->actors->of($caller);
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        // A key reaches no registration as its person or an instructor, so it changes it as an admin.
        $byStaff = $by->isKey() || $this->resources->changesAsStaff($caller, $eventRegistrationId);
        $expected = $request->expectedTotal();
        $mayCharge = $expected === null || $expected->amount <= 0 ? null : $this->mayCharge($caller, $by, $eventRegistrationId);
        if ($mayCharge !== null) {
            return $mayCharge;
        }
        $changed = $this->changes->change($eventRegistrationId, $request->pricingLevelId(), $by, $byStaff, $by->person, AddressDetails::of($request)->callerAddress(), $expected);
        if ($changed instanceof Refusal) {
            return $changed;
        }

        return new RegistrationPricingLevelChange(
            $this->resources->read($changed->registration, $caller),
            $changed->givenBack === null ? null : Money::of($changed->givenBack),
            $changed->heldAsCredit === null ? null : Money::of($changed->heldAsCredit),
            $changed->purchase === null ? null : PurchaseStarted::of($changed->purchase),
            $changed->charge === null ? null : PaymentsCharge::of($this->payments->chargeView($changed->charge)),
        );
    }

    /**
     * Whether the caller may charge the registration's payer's saved method (PAY-19): a personal token its
     * person narrowed only where it was given money's changing (API-18); the payer themselves, with no more
     * asked; anyone else only where they hold the permission to charge any invoice and the permission of the
     * class's matter, each for every record, and have given a recent reauthentication.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  ActedBy  $by  The caller's person, or an integration key.
     * @param  Registration  $registration  The registration.
     * @return ?Refusal `permissionMissing`, `secondFactorNeeded` or `reauthenticationNeeded`; null where they may.
     */
    private function mayCharge(Caller $caller, ActedBy $by, Registration $registration): ?Refusal
    {
        $narrowed = TokenChoice::refusal($caller, Permission::MoneyInvoicePay, true);
        if ($narrowed !== null) {
            return $narrowed;
        }
        if ($by->isPerson($this->rules->payerOf($registration, $this->reader->linesOf($registration)))) {
            return null;
        }
        $everyRecord = $this->permissions->checkAllRecords($caller, Permission::MoneyInvoicePay);
        if ($everyRecord !== true) {
            return $everyRecord->code === RefusalCode::SecondFactorNeeded ? $everyRecord : StandardRefusals::permissionMissing(Permission::MoneyInvoicePay);
        }
        $matters = $this->matters->allows($caller, [InvoiceLineType::ClassSeat, InvoiceLineType::MaterialsFee]);
        if ($matters !== true) {
            return $matters;
        }

        return $this->reauthentications->hasReauthentication($caller, Reauthentication::Recent, self::OPERATION_ID, [$registration->public_id])
            ? null
            : StandardRefusals::reauthenticationNeeded();
    }
}
