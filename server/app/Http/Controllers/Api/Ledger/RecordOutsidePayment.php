<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Ledger;

use App\Contracts\People\PersonRecords;
use App\Http\Requests\Ledger\RecordOutsidePaymentRequest;
use App\Http\Resources\Ledger\LedgerPayment;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Services\Billing\EndedTerms;
use App\Services\Ledger\Ledger;
use App\Services\Ledger\LedgerReader;
use App\Services\PaymentReports\CompanyReferences;
use App\Services\Payments\Charger;
use App\Services\Purchases\Purchases;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Record a payment made outside the system against an invoice (docs/design.md PAY-12): cash, a check or a
 * bank transfer, with the day it was received and a note, recorded under the admin who records it. It pays
 * the invoice's lines in their order, and what it pays beyond what is owed is kept as credit to the payer.
 * Each line it pays in full has what follows it carried out at once, and the payer is told. An invoice an
 * import brought takes none while the system it was brought from still bills it (MIG-14), and an invoice
 * still owed on for a term whose membership or service has ended takes none (PAY-29). It takes an
 * `Idempotency-Key`, so a second press records no second payment (API-4, PAY-16).
 */
final readonly class RecordOutsidePayment
{
    /**
     * @param  Ledger  $ledger  Records it.
     * @param  LedgerReader  $reader  Reads it back for the answer.
     * @param  PersonRecords  $people  The admin.
     * @param  EndedTerms  $endedTerms  Whether what a line still owed on is for has ended.
     * @param  Purchases  $purchases  The purchase a payment paid for.
     * @param  CompanyReferences  $references  The payment company's own id for the payment's charge.
     */
    public function __construct(
        private Ledger $ledger,
        private LedgerReader $reader,
        private PersonRecords $people,
        private EndedTerms $endedTerms,
        private Purchases $purchases,
        private CompanyReferences $references,
    ) {}

    /**
     * Record it.
     *
     * @param  RecordOutsidePaymentRequest  $request  How, how much, the day and the note.
     * @param  Invoice  $invoiceId  The invoice the path named.
     * @return LedgerPayment|Refusal A refusal with code `inChargeElsewhere` for an invoice an import
     *                               brought that its source still bills, `nothingOwed` for an invoice
     *                               nothing is owed on, `termEnded` for an invoice with a line still owed
     *                               on of a term whose membership or service has ended, or
     *                               `currencyRefused` for an amount in another currency than the
     *                               organization's.
     */
    public function __invoke(RecordOutsidePaymentRequest $request, Invoice $invoiceId): LedgerPayment|Refusal
    {
        $callerId = Caller::of($request)->personId;
        $by = $callerId === null ? null : $this->people->find($callerId->value);
        $lines = $this->reader->linesOf($invoiceId);
        $figures = $this->reader->figures(array_map(static fn (InvoiceLine $line): int => $line->id, $lines));
        if ($this->endedTerms->firstEnded(array_values(array_filter($lines, static fn (InvoiceLine $line): bool => ($figures[$line->id] ?? null)?->owed() > 0))) !== null) {
            return Charger::termEnded();
        }
        $payment = $this->ledger->recordOutsidePayment($invoiceId, $request->amount(), $request->howPaid(), $request->receivedOn(), $request->note(), $by);
        if ($payment instanceof Refusal) {
            return $payment;
        }

        return LedgerPayment::of($this->reader->paymentView($payment), $by?->publicId(), $this->purchases->paidBy($payment), $this->references->of($payment));
    }
}
