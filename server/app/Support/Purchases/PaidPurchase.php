<?php

declare(strict_types=1);

namespace App\Support\Purchases;

use App\Enums\Purchases\PurchaseState;
use App\Models\Purchases\Purchase;

/**
 * The purchase a payment paid for, with where it stands now (docs/design.md PAY-2, PAY-41): what a payment
 * that could not be applied names, so the treasurer reads what it was for and why it was not given.
 */
final readonly class PaidPurchase
{
    /**
     * @param  Purchase  $purchase  The purchase whose checkout's charge the payment records.
     * @param  PurchaseState  $state  Where it stands, worked out now.
     */
    public function __construct(
        public Purchase $purchase,
        public PurchaseState $state,
    ) {}
}
