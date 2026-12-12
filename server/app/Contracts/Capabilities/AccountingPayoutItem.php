<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Enums\Payments\PaymentSettlementItemType;

/**
 * One item of a payout posted to the books (docs/design.md QBO-8, INT-18), with what the books hold of it:
 * for a payment or refund, the reference of its own posting.
 */
final readonly class AccountingPayoutItem
{
    /**
     * @param  PaymentSettlementItemType  $type  What it is.
     * @param  string  $providerReference  The payment company's id for it.
     * @param  int  $amount  What it moved the payout by, in minor units.
     * @param  int  $fee  What the company kept of it, in minor units.
     * @param  ?string  $postedReference  For a payment or refund, the books' id of its own posting; null otherwise.
     */
    public function __construct(
        public PaymentSettlementItemType $type,
        public string $providerReference,
        public int $amount,
        public int $fee,
        public ?string $postedReference = null,
    ) {}
}
