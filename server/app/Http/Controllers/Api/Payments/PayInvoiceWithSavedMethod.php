<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Payments;

use App\Contracts\People\PersonRecords;
use App\Contracts\PermissionAnswer;
use App\Contracts\ReauthenticationVerifier;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Payments\PaymentsChargeOrigin;
use App\Http\Resources\Payments\PaymentsCharge;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Services\Ledger\LedgerReader;
use App\Services\Payments\Charger;
use App\Services\Payments\PaymentsReader;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Ledger\LedgerReferences;
use App\Support\Payments\ChargeOrder;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Charge an invoice to its payer's saved payment method (docs/design.md PAY-16, PAY-19, D197): the charge
 * is ordered now, for what each line still owes, and carried out afterwards by a worker, so the answer is
 * the charge, not yet settled, which the client reads until it is. The payer pays their own invoice with
 * no reauthentication. Anyone else charges it only where they hold the permission for every record, as an
 * admin's role gives it: a household's payer never charges another person's saved method, and is
 * answered that the invoice is not found. That admin is asked for a recent reauthentication, and the charge is
 * recorded under them. Charging is for a person only: no integration key is given the permission
 * (PRM-14, R306). It is refused without an `Idempotency-Key`, and an invoice whose lines a charge not yet
 * settled is already paying is answered with that charge, so a second press charges nothing more (API-4,
 * PAY-16).
 */
final readonly class PayInvoiceWithSavedMethod
{
    /** The operation's id, for the reauthentication it asks of an admin. */
    private const string OPERATION_ID = 'payInvoiceWithSavedMethod';

    /**
     * @param  Charger  $charger  Orders the charge.
     * @param  LedgerReader  $ledger  The invoice's lines and its payer.
     * @param  PaymentsReader  $reader  Reads the charge back for the answer.
     * @param  PersonRecords  $people  The caller.
     * @param  ReauthenticationVerifier  $reauthentications  Whether an admin gave a recent reauthentication.
     * @param  PermissionAnswer  $permissions  Whether a caller who is not the payer holds the permission for every record.
     */
    public function __construct(
        private Charger $charger,
        private LedgerReader $ledger,
        private PaymentsReader $reader,
        private PersonRecords $people,
        private ReauthenticationVerifier $reauthentications,
        private PermissionAnswer $permissions,
    ) {}

    /**
     * Order the charge.
     *
     * @param  Request  $request  The call, which takes no input.
     * @param  Invoice  $invoiceId  The invoice the path named.
     * @return PaymentsCharge|Refusal A refusal with code `notFound` for a caller who is not the invoice's
     *                                payer and does not hold the permission for every record;
     *                                `secondFactorNeeded` where only their powers are not live;
     *                                `reauthenticationNeeded` for an admin who has not given a recent reauthentication;
     *                                `currencyRefused` for an invoice in another currency than the
     *                                organization charges in now; `nothingOwed` for an invoice nothing
     *                                is owed on;
     *                                `noSavedMethod` for a payer with no saved method;
     *                                `pluginNotOffered` where the method's plugin charges nothing now;
     *                                `inChargeElsewhere` for a line of something another system bills.
     */
    public function __invoke(Request $request, Invoice $invoiceId): PaymentsCharge|Refusal
    {
        $caller = Caller::of($request);
        $by = $caller->personId === null ? null : $this->people->find($caller->personId->value);
        $payer = $this->ledger->view($invoiceId)->payer;
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $forPayer = $by->id !== $payer->id;
        if ($forPayer) {
            $everyRecord = $this->permissions->holdsForEveryRecord($caller, Permission::MoneyInvoicePay);
            if ($everyRecord !== true) {
                return $everyRecord->code === RefusalCode::SecondFactorNeeded ? $everyRecord : StandardRefusals::notFound();
            }
        }
        if ($forPayer && ! $this->reauthentications->hasReauthentication($caller, Reauthentication::Recent, self::OPERATION_ID, [$invoiceId->public_id])) {
            return StandardRefusals::reauthenticationNeeded();
        }
        $lines = array_values(array_filter($this->ledger->linesOf($invoiceId), static fn (InvoiceLine $line): bool => $line->amount > 0));
        if ($lines === []) {
            return new Refusal(RefusalCode::NothingOwed, 'Nothing is owed on this invoice, so there is nothing to pay.', 'The invoice has no line that charges anything.');
        }
        $charge = $this->charger->chargeSavedMethod(new ChargeOrder(
            $payer,
            $lines,
            PaymentsChargeOrigin::InvoicePayment,
            'Invoice '.LedgerReferences::of($invoiceId->public_id),
            payerPresent: ! $forPayer,
            orderedBy: $forPayer ? $by : null,
        ));
        if ($charge instanceof Refusal) {
            return $charge;
        }

        return PaymentsCharge::of($this->reader->chargeView($charge));
    }
}
