<?php

declare(strict_types=1);

namespace App\Support\Billing;

use App\Enums\Billing\BillingRunOutcome;

/**
 * One row of a billing run, as read (docs/design.md PAY-33): the day, the payer, what the schedule did,
 * the invoice and the charge it made, and why.
 */
final readonly class BillingRunRow
{
    /**
     * @param  string  $onDay  The day, `Y-m-d`.
     * @param  string  $payerPersonId  The payer's public id.
     * @param  BillingRunOutcome  $outcome  What the schedule did.
     * @param  ?string  $invoiceId  The public id of the invoice; null for none.
     * @param  ?string  $chargeId  The public id of the charge; null for none.
     * @param  string  $words  Why, in words for an admin.
     */
    public function __construct(
        public string $onDay,
        public string $payerPersonId,
        public BillingRunOutcome $outcome,
        public ?string $invoiceId,
        public ?string $chargeId,
        public string $words,
    ) {}
}
