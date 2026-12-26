<?php

declare(strict_types=1);

namespace App\Http\Resources\Purchases;

use App\Enums\Purchases\PurchaseRefundState;
use App\Http\Resources\Memberships\Money;
use App\Support\Contract\Example;
use App\Support\Purchases\PurchaseRefund as PurchaseRefundValue;

/**
 * Where the money of a purchase that could not be given is, as the API gives it (PAY-24):
 * `underWay` while it is being refunded to the payment method that paid, `refunded` once it was, and
 * `heldAsCredit` where it could not be refunded now and an admin decides whether to refund it or let the
 * buyer spend it, and `releasedAsCredit` once an admin let the buyer spend it.
 */
#[Example(['state' => 'underWay'])]
final readonly class PurchaseRefund
{
    /**
     * @param  PurchaseRefundState  $state  Where the money is.
     * @param  Money  $amount  What the refund gives back or gave back; for credit, how much.
     */
    public function __construct(
        public PurchaseRefundState $state,
        public Money $amount,
    ) {}

    /**
     * The answer for where a purchase's money is.
     *
     * @param  PurchaseRefundValue  $refund  Where it is.
     */
    public static function of(PurchaseRefundValue $refund): self
    {
        return new self($refund->state, Money::of($refund->amount));
    }
}
