<?php

declare(strict_types=1);

namespace App\Support\Ledger;

use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Models\Ledger\InvoiceLineTax;

/**
 * How much one payment paid of one line (docs/design.md PAY-5, PAY-13): the receipt's line, with the
 * line's invoice and taxes.
 */
final readonly class PaidLineShare
{
    /**
     * @param  InvoiceLine  $line  The line.
     * @param  Invoice  $invoice  Its invoice.
     * @param  list<InvoiceLineTax>  $taxes  The line's taxes.
     * @param  int  $amount  What the payment paid of it, tax included, in minor units.
     */
    public function __construct(
        public InvoiceLine $line,
        public Invoice $invoice,
        public array $taxes,
        public int $amount,
    ) {}
}
