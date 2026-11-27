<?php

declare(strict_types=1);

namespace App\Support\Pricing;

use App\Support\Memberships\Money;
use App\Support\Money\Rounding;

/**
 * A share of an amount, for a rate kept as a whole count of millionths (docs/design.md PAY-66, PAY-68,
 * PAY-17; the plan's decisions 15 and 16): 7.5% is 75000. The share is the amount's fraction rounded to the
 * nearest minor unit, a half up ({@see Money::fraction()}), and worked the same way on either side of
 * nothing, so a credit line gives back to the minor unit what the same charge took.
 */
final class Millionths
{
    /** The whole: a rate of one million millionths is all of an amount. */
    public const int WHOLE = 1_000_000;

    /**
     * The share of an amount a rate gives, rounded half up, away from nothing.
     *
     * @param  Money  $amount  The amount; below nothing for a credit.
     * @param  int  $millionths  The rate, from nothing to {@see self::WHOLE}.
     *
     * @throws \InvalidArgumentException When the rate is outside those bounds.
     */
    public static function shareOf(Money $amount, int $millionths): Money
    {
        if ($millionths < 0 || $millionths > self::WHOLE) {
            throw new \InvalidArgumentException("A rate is from nothing to the whole, in millionths: {$millionths} is not.");
        }

        return $amount->fraction($millionths, self::WHOLE, Rounding::HalfUp);
    }
}
