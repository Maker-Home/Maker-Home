<?php

declare(strict_types=1);

namespace App\Support\Ledger;

use App\Support\Memberships\Money;
use App\Support\Money\Rounding;

/**
 * How a refund of part of a line is split between the line's price and its taxes (docs/design.md
 * PAY-69): each tax gives back its share of the amount, as it holds that share of the line's total,
 * rounded to the nearest minor unit, a half up ({@see Money::fraction()}); the price gives back the rest.
 */
final class RefundShares
{
    /**
     * One tax's share of an amount given back.
     *
     * @param  Money  $amount  What goes back of the line, tax included, nothing or more.
     * @param  int  $tax  The tax's amount on the line, in minor units, nothing or more.
     * @param  int  $total  The line's total, tax included, in minor units, above nothing.
     *
     * @throws \InvalidArgumentException When an amount is below nothing or the total is not above nothing.
     */
    public static function share(Money $amount, int $tax, int $total): Money
    {
        if ($amount->amount < 0 || $tax < 0 || $total <= 0) {
            throw new \InvalidArgumentException('A share is worked out of amounts above nothing.');
        }

        return $amount->fraction($tax, $total, Rounding::HalfUp);
    }
}
