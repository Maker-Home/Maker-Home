<?php

declare(strict_types=1);

namespace App\Http\Resources\ShadowBilling;

use App\Http\Resources\Memberships\Money;

/**
 * What this system would have charged for a term, priced on the day it fell due (docs/design.md MIG-15,
 * MIG-40): the price before tax, the tax as its own amount, and the total.
 */
final readonly class ShadowChargeExpected
{
    /**
     * @param  Money  $beforeTax  The price before tax.
     * @param  Money  $tax  The tax on it.
     * @param  Money  $total  The price with its tax.
     */
    public function __construct(
        public Money $beforeTax,
        public Money $tax,
        public Money $total,
    ) {}
}
