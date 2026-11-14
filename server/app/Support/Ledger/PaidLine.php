<?php

declare(strict_types=1);

namespace App\Support\Ledger;

use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Models\Ledger\Payment;

/**
 * A line of an invoice that has just become paid in full (docs/design.md PAY-24, decision 11 of the
 * plan): the line, its invoice, and the payment that finished paying it, where a payment did.
 */
final readonly class PaidLine
{
    /**
     * @param  InvoiceLine  $line  The line.
     * @param  Invoice  $invoice  Its invoice.
     * @param  ?Payment  $payment  The payment that finished paying it; null where a credit or a line that
     *                             gives back did.
     */
    public function __construct(
        public InvoiceLine $line,
        public Invoice $invoice,
        public ?Payment $payment,
    ) {}
}
