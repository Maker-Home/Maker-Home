<?php

declare(strict_types=1);

namespace App\Support\Money;

/**
 * The three ways a division of money is rounded to a whole minor unit (docs/codingStandards.md, Database
 * and data). A division states its way, and there are no others.
 */
enum Rounding
{
    /** To the nearest whole, a half away from nothing: for a rate of an amount, as a tax, a share off or pay by the hour. */
    case HalfUp;

    /** Down, toward the smaller whole on either side of nothing: only where a requirement says down. */
    case Floor;

    /** Up, toward the larger whole on either side of nothing: only where a requirement says up. */
    case Ceiling;

    /**
     * A whole number divided by a positive one, rounded this way. Only whole numbers are used.
     *
     * @param  int  $numerator  What is divided, of either sign.
     * @param  int  $denominator  What it is divided by, above nothing.
     *
     * @throws \InvalidArgumentException When the denominator is nothing or less: a caller's mistake.
     */
    public function divide(int $numerator, int $denominator): int
    {
        if ($denominator < 1) {
            throw new \InvalidArgumentException("An amount is divided by a whole number above nothing, and {$denominator} is not one.");
        }
        // intdiv() rounds toward nothing and the remainder takes the numerator's sign.
        $quotient = intdiv($numerator, $denominator);
        $remainder = $numerator % $denominator;
        if ($remainder === 0) {
            return $quotient;
        }

        return match ($this) {
            self::Floor => $remainder < 0 ? $quotient - 1 : $quotient,
            self::Ceiling => $remainder > 0 ? $quotient + 1 : $quotient,
            // A half or more of the denominator left over rounds away from nothing; written so that no sum can overflow.
            self::HalfUp => abs($remainder) >= $denominator - abs($remainder) ? $quotient + ($remainder < 0 ? -1 : 1) : $quotient,
        };
    }
}
