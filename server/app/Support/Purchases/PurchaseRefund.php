<?php

declare(strict_types=1);

namespace App\Support\Purchases;

use App\Enums\Purchases\PurchaseRefundState;
use App\Support\Memberships\Money;

/**
 * Where the money of a purchase that could not be given is (docs/design.md PAY-24): its state, and how much.
 */
final readonly class PurchaseRefund
{
    /**
     * @param  PurchaseRefundState  $state  Where the money is.
     * @param  Money  $amount  What the refund gives back or gave back; for credit, how much of the payments' credit is held or was released.
     */
    public function __construct(
        public PurchaseRefundState $state,
        public Money $amount,
    ) {}
}
