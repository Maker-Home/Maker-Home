<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Payments;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Payments\PaymentsChargeOrigin;
use App\Http\Resources\Payments\PaymentsCharge;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\Ledger\LedgerReader;
use App\Services\Payments\ChargeMatters;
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
 * answered that the invoice is not found. That admin is asked for a recent reauthentication by the layer, as
 * one who reaches the invoice by a role and not as its payer, and the charge is recorded under them. An admin
 * charges only for the matters their roles manage (PAY-19): each line that still owes asks the permission of
 * its matter, a membership's or a service's the permission that assigns a membership, a class's the
 * permission that registers a person for an event, and a donation or a general fee, which belong to no
 * matter, the permission that bills an account now, which also stands for every matter. A line already
 * paid is not asked. One the admin may not charge for refuses the whole invoice with `permissionMissing`,
 * naming the permission, and nothing is charged, so an invoice with lines of more than one matter is
 * charged only by one who may do each. An integration key given the permission is never the payer present:
 * it charges any payer's saved method, its maker's included, as an admin charges another's, asked the same
 * permissions, and the charge is recorded under the key (API-22); until the migration that keeps the key
 * has run, a key is refused as unavailable. It is refused without an `Idempotency-Key`, and an invoice
 * whose lines a charge not yet settled is already paying is answered with that charge, so a second press
 * charges nothing more (API-4, PAY-16).
 */
final readonly class PayInvoiceWithSavedMethod
{
    /**
     * @param  Charger  $charger  Orders the charge.
     * @param  LedgerReader  $ledger  The invoice's lines and its payer.
     * @param  PaymentsReader  $reader  Reads the charge back for the answer.
     * @param  ActedByCaller  $actors  Who pays: the caller's person, or an integration key.
     * @param  KeyColumns  $keyColumns  Whether a charge keeps the key yet.
     * @param  PermissionAnswer  $permissions  Whether a caller who is not the payer holds the permission for every record.
     * @param  ChargeMatters  $matters  Whether that caller may charge for the matters of the lines that still owe.
     */
    public function __construct(
        private Charger $charger,
        private LedgerReader $ledger,
        private PaymentsReader $reader,
        private ActedByCaller $actors,
        private KeyColumns $keyColumns,
        private PermissionAnswer $permissions,
        private ChargeMatters $matters,
    ) {}

    /**
     * Order the charge.
     *
     * @param  Request  $request  The call, which takes no input.
     * @param  Invoice  $invoiceId  The invoice the path named.
     * @return PaymentsCharge|Refusal A refusal with code `notFound` for a caller who is not the invoice's
     *                                payer and does not hold the permission for every record;
     *                                `permissionMissing`, naming it, for such a caller who lacks the
     *                                permission of a matter a line that still owes belongs to;
     *                                `secondFactorNeeded` where only their powers are not live;
     *                                `currencyRefused` for an invoice in another currency than the
     *                                organization charges in now; `nothingOwed` for an invoice nothing
     *                                is owed on;
     *                                `noSavedMethod` for a payer with no saved method;
     *                                `pluginNotOffered` where the method's plugin charges nothing now;
     *                                `inChargeElsewhere` for a line of something another system bills;
     *                                `noCredential` for a caller who is neither a person on file nor a
     *                                key; `unavailable` for a key while the update that keeps it has not
     *                                run.
     */
    public function __invoke(Request $request, Invoice $invoiceId): PaymentsCharge|Refusal
    {
        $caller = Caller::of($request);
        $by = $this->actors->of($caller);
        $view = $this->ledger->view($invoiceId);
        $payer = $view->payer;
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $pending = $this->keyColumns->refusal($by, 'pay invoices', ['charges.ordered_by_integration_key_id']);
        if ($pending !== null) {
            return $pending;
        }
        // A key is never the payer present: it pays for the payer, its maker's invoice included.
        $forPayer = ! $by->isPerson($payer);
        if ($forPayer) {
            $everyRecord = $this->permissions->holdsForEveryRecord($caller, Permission::MoneyInvoicePay);
            if ($everyRecord !== true) {
                return $everyRecord->code === RefusalCode::SecondFactorNeeded ? $everyRecord : StandardRefusals::notFound();
            }
        }
        $lines = array_values(array_filter($this->ledger->linesOf($invoiceId), static fn (InvoiceLine $line): bool => $line->amount > 0));
        if ($forPayer) {
            $matters = $this->matters->allows($caller, $this->owingTypes($lines));
            if ($matters !== true) {
                return $matters;
            }
        }
        if ($lines === []) {
            return new Refusal(RefusalCode::NothingOwed, 'Nothing is owed on this invoice, so there is nothing to pay.', 'The invoice has no line that charges anything.');
        }
        // An invoice that owes nothing may belong to a former payer of a household, who no longer owes it (MEM-2).
        if ($view->owed() === 0) {
            return new Refusal(RefusalCode::NothingOwed, 'Nothing is owed on this invoice, so there is nothing to pay.', 'Every line of the invoice owes nothing.');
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

    /**
     * The types of the lines that still owe something.
     *
     * @param  list<InvoiceLine>  $lines  The lines that charge something.
     * @return list<InvoiceLineType>
     */
    private function owingTypes(array $lines): array
    {
        $figures = $this->ledger->figures(array_map(static fn (InvoiceLine $line): int => $line->id, $lines));
        $types = [];
        foreach ($lines as $line) {
            if (isset($figures[$line->id]) && $figures[$line->id]->owed() > 0) {
                $types[] = $line->type;
            }
        }

        return $types;
    }
}
