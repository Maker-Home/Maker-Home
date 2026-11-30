<?php

declare(strict_types=1);

namespace App\Http\Resources\Billing;

use App\Enums\Billing\BillingRunOutcome;
use App\Enums\Payments\PaymentsChargeState;
use App\Http\Resources\Reference;
use App\Support\Contract\Derived;
use App\Support\Contract\References;
use App\Support\PublicId;

/**
 * What a billing run did for one payer on one day (docs/design.md PAY-33): charged, invoiced, left out
 * and why, with the invoice and the charge, and where the charge stands now.
 */
final readonly class BillingRunEntry
{
    /**
     * @param  string  $onDay  The day, `Y-m-d`.
     * @param  ?Reference  $payer  The payer, named whole; null where the caller may not be given that person.
     * @param  BillingRunOutcome  $outcome  What the schedule did.
     * @param  ?PublicId  $invoiceId  The invoice it raised; null for none.
     * @param  ?PublicId  $chargeId  The charge it ordered; null for none.
     * @param  ?PaymentsChargeState  $chargeState  Where that charge stands now, failed among them; null for none.
     * @param  string  $words  Why, in words for an admin.
     */
    public function __construct(
        public string $onDay,
        #[Derived] #[References('person')] public ?Reference $payer,
        public BillingRunOutcome $outcome,
        public ?PublicId $invoiceId,
        public ?PublicId $chargeId,
        #[Derived] public ?PaymentsChargeState $chargeState,
        public string $words,
    ) {}
}
