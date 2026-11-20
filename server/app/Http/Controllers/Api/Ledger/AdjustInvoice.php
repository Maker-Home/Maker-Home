<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Ledger;

use App\Enums\Catalogue\RefusalCode;
use App\Http\Requests\Ledger\AdjustInvoiceRequest;
use App\Http\Resources\Ledger\LedgerInvoice;
use App\Models\Ledger\Invoice;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\Ledger\Ledger;
use App\Services\Ledger\LedgerReader;
use App\Services\Payments\CreditFirstCharges;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Void or waive part or all of a line of an invoice (docs/design.md PAY-5, P7): a correction of its own,
 * naming the line, which is never changed. An amount waived forgives no more than is still owed on the
 * line. A void takes no more than is not yet voided of the line, and what was paid of the line beyond what
 * it then stands at comes back to the payer as credit. It answers the invoice as it now stands. It takes an
 * `Idempotency-Key`, so a second press adjusts nothing twice (API-4). An integration key's adjustment
 * records the key as who made it (API-22).
 */
final readonly class AdjustInvoice
{
    /**
     * @param  Ledger  $ledger  Writes the adjustment.
     * @param  LedgerReader  $reader  The line, and the invoice for the answer.
     * @param  ActedByCaller  $actors  Who makes it: the admin, or an integration key.
     * @param  KeyColumns  $keyColumns  Whether an adjustment keeps the key that made it yet.
     * @param  CreditFirstCharges  $credits  What of the payer's credit would come off paying it now, for the answer.
     */
    public function __construct(
        private Ledger $ledger,
        private LedgerReader $reader,
        private ActedByCaller $actors,
        private KeyColumns $keyColumns,
        private CreditFirstCharges $credits,
    ) {}

    /**
     * Adjust it.
     *
     * @param  AdjustInvoiceRequest  $request  The type, the line, the amount and the reason.
     * @param  Invoice  $invoiceId  The invoice the path named.
     * @return LedgerInvoice|Refusal A refusal with code `noCredential` for a caller who is neither a
     *                               person nor a key; `unknownReference` for a line that is not this
     *                               invoice's, `currencyRefused` for an amount in another currency than the
     *                               invoice's, or `nothingOwed` for an amount waived beyond what is owed
     *                               on the line or a void beyond what is not yet voided of it; `unavailable`
     *                               for a key while the update that keeps it has not run.
     */
    public function __invoke(AdjustInvoiceRequest $request, Invoice $invoiceId): LedgerInvoice|Refusal
    {
        $line = $this->reader->lineOf($invoiceId, $request->lineId());
        if ($line === null || $line->amount <= 0) {
            return new Refusal(RefusalCode::UnknownReference, 'That is not a line of this invoice that charges something.', 'lineId names no line of this invoice above nothing.', ['lineId' => 'No such line on this invoice.']);
        }
        $amount = $request->amount();
        if ($amount->currency !== $invoiceId->currency) {
            return new Refusal(RefusalCode::CurrencyRefused, "This invoice is in {$invoiceId->currency}.", "The amount is in {$amount->currency}; the invoice is in {$invoiceId->currency}.", ['amount.currency' => "The invoice is in {$invoiceId->currency}."]);
        }
        $by = $this->actors->of(Caller::of($request));
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $pending = $this->keyColumns->refusal($by, 'adjust invoices', ['invoice_adjustments.made_by_integration_key_id']);
        if ($pending !== null) {
            return $pending;
        }
        $adjusted = $this->ledger->adjust($invoiceId, $line, $request->type(), $amount->amount, $request->reason(), $by);
        if ($adjusted instanceof Refusal) {
            return $adjusted;
        }

        $view = $this->reader->view($invoiceId);

        return LedgerInvoice::of($view, $this->credits->ofInvoice($view));
    }
}
