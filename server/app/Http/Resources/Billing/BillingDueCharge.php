<?php

declare(strict_types=1);

namespace App\Http\Resources\Billing;

use App\Enums\Billing\BillingRunOutcome;
use App\Enums\Payments\PaymentsChargeState;
use App\Support\PublicId;

/**
 * What charging an account now did (docs/design.md PAY-33): the invoice raised for what is due today, and
 * the charge ordered for it, or none, which the client reads until it is settled.
 */
final readonly class BillingDueCharge
{
    /**
     * @param  BillingRunOutcome  $outcome  What it came to.
     * @param  PublicId  $invoiceId  The invoice raised for what is due.
     * @param  ?PublicId  $chargeId  The charge ordered for it; null where none was.
     * @param  ?PaymentsChargeState  $chargeState  Where that charge stands now; null for none.
     * @param  string  $words  Why, in words for an admin.
     */
    public function __construct(
        public BillingRunOutcome $outcome,
        public PublicId $invoiceId,
        public ?PublicId $chargeId,
        public ?PaymentsChargeState $chargeState,
        public string $words,
    ) {}
}
