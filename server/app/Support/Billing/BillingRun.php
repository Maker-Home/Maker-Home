<?php

declare(strict_types=1);

namespace App\Support\Billing;

use App\Enums\Billing\BillingRunOutcome;
use App\Models\Ledger\Invoice;
use App\Models\Payments\Charge;

/**
 * What the billing schedule did for one payer on one day (docs/design.md PAY-6, PAY-7, PAY-33): what it
 * came to, the invoice it raised, and the charge it ordered, where it ordered one. Asked again for the same
 * payer and day, it answers the same invoice and charge.
 */
final readonly class BillingRun
{
    /**
     * @param  BillingRunOutcome  $outcome  What it came to.
     * @param  Invoice  $invoice  The invoice raised for what fell due.
     * @param  ?Charge  $charge  The charge ordered for it; null where none was.
     * @param  string  $words  Why, in words for an admin.
     */
    public function __construct(
        public BillingRunOutcome $outcome,
        public Invoice $invoice,
        public ?Charge $charge,
        public string $words,
    ) {}
}
