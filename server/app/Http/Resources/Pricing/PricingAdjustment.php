<?php

declare(strict_types=1);

namespace App\Http\Resources\Pricing;

use App\Http\Resources\Memberships\Money;
use App\Support\Contract\Example;
use App\Support\Ledger\PriceAdjustment;

/**
 * One change a price rule made to a line's price before tax, as the API gives it (PAY-17,
 * INT-10): a discount is below nothing.
 */
#[Example(['reason' => 'Code MAKER10'])]
final readonly class PricingAdjustment
{
    /**
     * @param  Money  $amount  What it adds to the line's price: below nothing for a discount.
     * @param  string  $reason  Why, for the payer: the code used.
     */
    public function __construct(
        public Money $amount,
        public string $reason,
    ) {}

    /**
     * The answer for an adjustment.
     *
     * @param  PriceAdjustment  $adjustment  The adjustment.
     */
    public static function of(PriceAdjustment $adjustment): self
    {
        return new self(Money::of($adjustment->amount), $adjustment->reason);
    }
}
