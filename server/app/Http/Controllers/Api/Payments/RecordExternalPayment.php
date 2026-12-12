<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Payments;

use App\Http\Requests\Payments\RecordExternalPaymentRequest;
use App\Http\Resources\Ledger\LedgerPayment;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Services\Billing\EndedTerms;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\Ledger\Ledger;
use App\Services\Ledger\LedgerReader;
use App\Services\PaymentReports\PaymentResources;
use App\Services\Payments\Charger;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Record a payment made outside the system against an invoice (docs/design.md PAY-12): cash, a check or a
 * bank transfer, with the day it was received and a note, recorded under the admin who records it. It pays
 * the invoice's lines in their order, and what it pays beyond what is owed is kept as credit to the payer.
 * Each line it pays in full has what follows it carried out at once, and the payer is told. An invoice an
 * import brought takes none while the system it was brought from still bills it (MIG-14), and an invoice
 * still owed on for a term whose membership or service has ended takes none (PAY-29). It takes an
 * `Idempotency-Key`, so a second press records no second payment (API-4, PAY-16).
 *
 * An integration key given the permission records one too, and the payment records the key as who recorded it (API-22). Until the migration that keeps the key has run, a key is refused as unavailable.
 */
final readonly class RecordExternalPayment
{
    /**
     * @param  Ledger  $ledger  Records it.
     * @param  LedgerReader  $reader  Reads it back for the answer.
     * @param  ActedByCaller  $actors  Who records it: the caller's person, or an integration key.
     * @param  KeyColumns  $keyColumns  Whether the record keeps the key yet.
     * @param  EndedTerms  $endedTerms  Whether what a line still owed on is for has ended.
     * @param  PaymentResources  $resources  The payment as answered.
     */
    public function __construct(
        private Ledger $ledger,
        private LedgerReader $reader,
        private ActedByCaller $actors,
        private KeyColumns $keyColumns,
        private EndedTerms $endedTerms,
        private PaymentResources $resources,
    ) {}

    /**
     * Record it.
     *
     * @param  RecordExternalPaymentRequest  $request  How, how much, the day and the note.
     * @param  Invoice  $invoiceId  The invoice the path named.
     * @return LedgerPayment|Refusal A refusal: `unavailable` for a key while the update that keeps it has not run; or one with code `inChargeElsewhere` for an invoice an import
     *                               brought that its source still bills, `nothingOwed` for an invoice
     *                               nothing is owed on, `termEnded` for an invoice with a line still owed
     *                               on of a term whose membership or service has ended, or
     *                               `currencyRefused` for an amount in another currency than the
     *                               organization's.
     */
    public function __invoke(RecordExternalPaymentRequest $request, Invoice $invoiceId): LedgerPayment|Refusal
    {
        $by = $this->actors->of(Caller::of($request));
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $pending = $this->keyColumns->refusal($by, 'record payments made outside the system', ['payments.recorded_by_integration_key_id']);
        if ($pending !== null) {
            return $pending;
        }
        $lines = $this->reader->linesOf($invoiceId);
        $figures = $this->reader->figures(array_map(static fn (InvoiceLine $line): int => $line->id, $lines));
        if ($this->endedTerms->firstEnded(array_values(array_filter($lines, static fn (InvoiceLine $line): bool => ($figures[$line->id] ?? null)?->owed() > 0))) !== null) {
            return Charger::termEnded();
        }
        $payment = $this->ledger->recordExternalPayment($invoiceId, $request->amount(), $request->howPaid(), $request->receivedOn(), $request->note(), $by);
        if ($payment instanceof Refusal) {
            return $payment;
        }

        return $this->resources->read($payment);
    }
}
