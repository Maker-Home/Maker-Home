<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Contracts\Ledger\PayableLines;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Services\Billing\EndedTerms;
use App\Services\Ledger\LedgerReader;
use App\Support\Payments\BilledElsewhere;

/**
 * The lines a charge or credit may pay here now (docs/design.md PAY-29, MIG-14): above nothing, of an
 * invoice in the organization's currency, neither billed by another system nor billed at its import's
 * source, and for a term the one decider of ended terms says has not ended. It reads alone, and writes
 * nothing.
 */
final readonly class ChargeableLines implements PayableLines
{
    /**
     * @param  LedgerReader  $reader  The currency, and whether an invoice is billed at its source.
     * @param  EndedTerms  $endedTerms  Whether a line's term has ended.
     * @param  BilledElsewhere  $billedElsewhere  Whether another system bills what a line is for.
     */
    public function __construct(
        private LedgerReader $reader,
        private EndedTerms $endedTerms,
        private BilledElsewhere $billedElsewhere,
    ) {}

    /**
     * The lines of those given that may be paid here now, in their order.
     *
     * @param  list<InvoiceLine>  $lines  The lines.
     * @return list<InvoiceLine>
     */
    #[\Override]
    public function payableAmong(array $lines): array
    {
        if ($lines === []) {
            return [];
        }
        $currency = $this->reader->currency();
        $ended = $this->endedTerms->endedAmong($lines);
        $invoices = Invoice::query()->whereIn('id', array_map(static fn (InvoiceLine $line): int => $line->invoice_id, $lines))->get()->keyBy('id')->all();

        return array_values(array_filter($lines, function (InvoiceLine $line) use ($currency, $ended, $invoices): bool {
            $invoice = $invoices[$line->invoice_id] ?? null;

            return $line->amount > 0 && $invoice !== null && $invoice->currency === $currency
                && ! ($ended[$line->id] ?? false)
                && ! $this->billedElsewhere->bills($line) && ! $this->reader->billedAtSource($invoice);
        }));
    }
}
