<?php

declare(strict_types=1);

namespace App\Support\Pricing;

/**
 * A share of an amount, for a rate kept as a whole count of millionths (docs/design.md PAY-66; the plan's
 * decisions 15 and 16): 7.5% is 75000. The share is rounded to the nearest minor unit, half up, and
 * worked the same way on either side of nothing, so a credit line gives back to the minor unit what the
 * same charge took. Only whole numbers are used: no rounding of a float ever reaches money.
 */
final class Millionths
{
    /** The whole: a rate of one million millionths is all of an amount. */
    public const int WHOLE = 1_000_000;

    /**
     * The share of an amount a rate gives, rounded half up, away from nothing.
     *
     * @param  int  $amount  The amount, in minor units; below nothing for a credit.
     * @param  int  $millionths  The rate, from nothing to {@see self::WHOLE}.
     *
     * @throws \InvalidArgumentException When the rate is outside those bounds.
     */
    public static function shareOf(int $amount, int $millionths): int
    {
        if ($millionths < 0 || $millionths > self::WHOLE) {
            throw new \InvalidArgumentException("A rate is from nothing to the whole, in millionths: {$millionths} is not.");
        }
        $share = intdiv(abs($amount) * $millionths * 2 + self::WHOLE, self::WHOLE * 2);

        return $amount < 0 ? -$share : $share;
    }
}
