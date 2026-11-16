<?php

declare(strict_types=1);

namespace App\Support\Pricing;

/**
 * How an amount off is shared across the lines it applies to (docs/design.md PAY-17, PAY-68; the plan's
 * decision 15): in proportion to the lines' prices, so the order of the lines never changes what any line
 * is given, and the tax on each line is the same whichever comes first.
 *
 * Each line is given its share rounded down. The minor units left over go to the largest line, and where
 * that line has none of its price left to give, to the next largest. Between lines of equal price they go
 * by each line's own facts, which the caller gives as a text that sorts, the first first, so that a taxed
 * and an untaxed line of one price are given the same whichever stands first; only between lines whose
 * facts are the same too does the earlier position come first, and those are taxed alike. No line is ever
 * given more than its price, and the shares add up to the amount, or to all the prices where the amount is
 * more. Only whole numbers are used.
 */
final class AmountShares
{
    /**
     * Share an amount across lines.
     *
     * @param  int  $amount  The amount off, in minor units, more than nothing.
     * @param  array<int, int>  $prices  Each line's price, in minor units, more than nothing, by its position.
     * @param  array<int, string>  $facts  Each line's own facts, such as its type, what it is for and its class,
     *                                     as a text, by the same positions: what decides between lines of
     *                                     equal price. A line with none given sorts as an empty text.
     * @return array<int, int> Each line's share, by the same positions, in the same order.
     *
     * @throws \InvalidArgumentException When the amount or a price is nothing or less.
     */
    public static function of(int $amount, array $prices, array $facts = []): array
    {
        if ($amount < 1) {
            throw new \InvalidArgumentException('An amount off is more than nothing.');
        }
        foreach ($prices as $price) {
            if ($price < 1) {
                throw new \InvalidArgumentException('A line an amount off is shared across has a price.');
            }
        }
        $total = array_sum($prices);
        $shared = min($amount, $total);
        $shares = [];
        foreach ($prices as $position => $price) {
            $shares[$position] = intdiv($shared * $price, $total);
        }
        $left = $shared - array_sum($shares);
        $largestFirst = array_keys($prices);
        usort($largestFirst, static fn (int $one, int $other): int => [$prices[$other], $facts[$one] ?? '', $one] <=> [$prices[$one], $facts[$other] ?? '', $other]);
        foreach ($largestFirst as $position) {
            if ($left === 0) {
                break;
            }
            $given = min($left, $prices[$position] - $shares[$position]);
            $shares[$position] += $given;
            $left -= $given;
        }

        return $shares;
    }
}
