<?php

declare(strict_types=1);

namespace App\Support\Ledger;

use App\Enums\Ledger\LedgerInvoiceState;
use App\Http\Resources\Reference;
use App\Models\Ledger\Invoice;
use App\Models\People\Person;

/**
 * An invoice as read (docs/design.md PAY-5, PAY-13, P6): the invoice, its payer, its lines with what each
 * comes to, and what each payment paid of it. Its total, what is owed and where it stands are worked out
 * from the rows, never stored: where it stands is as the reader decided it, by the rule its lists use.
 */
final readonly class InvoiceView
{
    /**
     * @param  Invoice  $invoice  The invoice.
     * @param  Person  $payer  Who pays it.
     * @param  Person  $raisedFor  The person it was raised for, who is the payer but for a household's invoice after the household's payer changed.
     * @param  string  $payerLegalName  The legal name of the person it was raised for, as it was when it was raised (MEM-13).
     * @param  list<LineView>  $lines  Its lines, in their order.
     * @param  list<PaidShare>  $payments  What each payment paid of it, the oldest first.
     * @param  LedgerInvoiceState  $state  Where it stands, as the reader decided it.
     * @param  string  $today  Today, `Y-m-d` in the organization's time zone, which tells whether it is overdue.
     * @param  ?Person  $raisedBy  The admin who raised it by hand; null for one the system raised.
     * @param  ?Reference  $raisedByIntegrationKey  The integration key that raised it by hand, where a key did; null otherwise.
     */
    public function __construct(
        public Invoice $invoice,
        public Person $payer,
        public Person $raisedFor,
        public string $payerLegalName,
        public array $lines,
        public array $payments,
        private LedgerInvoiceState $state,
        public string $today,
        public ?Person $raisedBy = null,
        public ?Reference $raisedByIntegrationKey = null,
    ) {}

    /**
     * What it charged in all, every line and its tax, those that give back taken off.
     */
    public function total(): int
    {
        return array_sum(array_map(static fn (LineView $line): int => $line->figures->total, $this->lines));
    }

    /**
     * Its taxes, added up.
     */
    public function tax(): int
    {
        return array_sum(array_map(static fn (LineView $line): int => $line->figures->tax, $this->lines));
    }

    /**
     * What its lines charge after their adjustments.
     */
    public function charged(): int
    {
        return array_sum(array_map(static fn (LineView $line): int => $line->figures->charged(), $this->lines));
    }

    /**
     * What was received for it: by payments and by credit. What its own lines that give back paid of its
     * other lines is not counted, since its total already takes those lines off.
     */
    public function paid(): int
    {
        return array_sum(array_map(static fn (LineView $line): int => $line->figures->total > 0 ? $line->figures->received : 0, $this->lines));
    }

    /**
     * What is still owed on it.
     */
    public function owed(): int
    {
        return array_sum(array_map(static fn (LineView $line): int => $line->figures->owed(), $this->lines));
    }

    /**
     * Whether something is owed on it past its due day.
     */
    public function overdue(): bool
    {
        return $this->owed() > 0 && $this->invoice->due_on < $this->today;
    }

    /**
     * Where it stands.
     */
    public function state(): LedgerInvoiceState
    {
        return $this->state;
    }
}
