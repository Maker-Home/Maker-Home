<?php

declare(strict_types=1);

namespace App\Support\Ledger;

use App\Support\Memberships\Money;

/**
 * One change a price rule made to a line's price, before tax (docs/design.md PAY-17, INT-10): a discount
 * is below nothing, a surcharge above. It names the rule and says why, so the line shows how its price was
 * reached.
 */
final readonly class PriceAdjustment
{
    /**
     * @param  Money  $amount  What it adds to the line's price: below nothing for a discount.
     * @param  string  $reason  Why, for the payer: the code used, the offer that applied.
     * @param  string  $rule  The name of the rule that made it.
     *
     * @throws \InvalidArgumentException When the reason or the rule is empty.
     */
    public function __construct(
        public Money $amount,
        public string $reason,
        public string $rule,
    ) {
        if (trim($reason) === '' || trim($rule) === '') {
            throw new \InvalidArgumentException('An adjustment says why, and which rule made it.');
        }
    }
}
