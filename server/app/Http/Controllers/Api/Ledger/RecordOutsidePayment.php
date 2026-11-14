<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Ledger;

use App\Contracts\People\PersonRecords;
use App\Http\Requests\Ledger\RecordOutsidePaymentRequest;
use App\Http\Resources\Ledger\LedgerPayment;
use App\Models\Ledger\Invoice;
use App\Services\Ledger\Ledger;
use App\Services\Ledger\LedgerReader;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Record a payment made outside the system against an invoice (docs/design.md PAY-12): cash, a check or a
 * bank transfer, with the day it was received and a note, recorded under the admin who records it. It pays
 * the invoice's lines in their order, and what it pays beyond what is owed is kept as credit to the payer.
 * Each line it pays in full has what follows it carried out at once, and the payer is told. An invoice an
 * import brought takes none while the system it was brought from still bills it (MIG-14). It takes an
 * `Idempotency-Key`, so a second press records no second payment (API-4, PAY-16).
 */
final readonly class RecordOutsidePayment
{
    /**
     * @param  Ledger  $ledger  Records it.
     * @param  LedgerReader  $reader  Reads it back for the answer.
     * @param  PersonRecords  $people  The admin.
     */
    public function __construct(
        private Ledger $ledger,
        private LedgerReader $reader,
        private PersonRecords $people,
    ) {}

    /**
     * Record it.
     *
     * @param  RecordOutsidePaymentRequest  $request  How, how much, the day and the note.
     * @param  Invoice  $invoiceId  The invoice the path named.
     * @return LedgerPayment|Refusal A refusal with code `inChargeElsewhere` for an invoice an import
     *                               brought that its source still bills, `nothingOwed` for an invoice
     *                               nothing is owed on, or `currencyRefused` for an amount in another
     *                               currency than the organization's.
     */
    public function __invoke(RecordOutsidePaymentRequest $request, Invoice $invoiceId): LedgerPayment|Refusal
    {
        $callerId = Caller::of($request)->personId;
        $by = $callerId === null ? null : $this->people->find($callerId->value);
        $payment = $this->ledger->recordOutsidePayment($invoiceId, $request->amount(), $request->howPaid(), $request->receivedOn(), $request->note(), $by);
        if ($payment instanceof Refusal) {
            return $payment;
        }

        return LedgerPayment::of($this->reader->paymentView($payment), $by?->publicId());
    }
}
