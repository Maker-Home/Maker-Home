<?php

declare(strict_types=1);

namespace App\Support\Money;

use App\Support\Memberships\Money;

/**
 * An amount of money divided among parts, so that the parts always add up to it (docs/codingStandards.md,
 * Database and data): an amount off across the lines it applies to, a session's earnings among its
 * instructors.
 *
 * Each part is given the amount times its weight over the sum of the weights, rounded down. The units left
 * over go to the parts in the order the caller states, each taking as many as its limit allows. Where no
 * limits are stated, a part's limit is one unit above its rounded-down share, so the units go one each. A
 * part of no weight is given nothing. Where limits are stated, no part is given more than its limit, its
 * rounded-down share included, and where the limits of the parts with weight add up to less than the
 * amount, the parts add up to those limits. The order is a fact of the parts, such as a price or a row key,
 * never position alone. Only whole numbers are used.
 */
final class Allocation
{
    /**
     * Divide an amount among parts.
     *
     * @param  Money  $amount  The amount, nothing or more.
     * @param  array<array-key, int>  $weights  Each part's weight, nothing or more, by the part's key.
     * @param  list<array-key>  $order  Every part's key once: the order in which the units left over are given.
     * @param  ?array<array-key, int>  $limits  The most each part may be given, in minor units, nothing or
     *                                          more, by the same keys; null where no limits are stated.
     * @return array<array-key, Money> Each part's share, by the weights' keys, in their order.
     *
     * @throws \InvalidArgumentException When the amount, a weight or a limit is below nothing, the order or
     *                                   the limits do not name exactly the parts, the weights add up to
     *                                   nothing while the amount is more, or a sum is too large for an
     *                                   integer: each a caller's mistake.
     */
    public static function of(Money $amount, array $weights, array $order, ?array $limits = null): array
    {
        self::checked($amount, $weights, $order, $limits);
        $total = self::sum($weights);
        if ($total === 0) {
            // Only an amount of nothing reaches here: an amount with no weight to go by is refused.
            return array_map(static fn (int $weight): Money => new Money(0, $amount->currency), $weights);
        }
        $shares = [];
        $most = [];
        foreach ($weights as $key => $weight) {
            $share = $amount->fraction($weight, $total, Rounding::Floor)->amount;
            $most[$key] = $weight === 0 ? 0 : ($limits === null ? $share + 1 : $limits[$key]);
            $shares[$key] = min($share, $most[$key]);
        }
        $left = min($amount->amount, self::sum($most)) - self::sum($shares);
        foreach ($order as $key) {
            if ($left === 0) {
                break;
            }
            $given = min($left, $most[$key] - $shares[$key]);
            $shares[$key] += $given;
            $left -= $given;
        }

        return array_map(static fn (int $share): Money => new Money($share, $amount->currency), $shares);
    }

    /**
     * Refuse what no allocation can be made of.
     *
     * @param  Money  $amount  The amount.
     * @param  array<array-key, int>  $weights  The weights by key.
     * @param  list<array-key>  $order  The order of the keys.
     * @param  ?array<array-key, int>  $limits  The limits by key, or null.
     *
     * @throws \InvalidArgumentException As {@see self::of()} says.
     */
    private static function checked(Money $amount, array $weights, array $order, ?array $limits): void
    {
        if ($amount->amount < 0) {
            throw new \InvalidArgumentException('An amount divided among parts is nothing or more.');
        }
        if (min([0, ...array_values($weights), ...array_values($limits ?? [])]) < 0) {
            throw new \InvalidArgumentException('A weight or a limit of an allocation is nothing or more.');
        }
        $keys = array_keys($weights);
        $named = $order;
        sort($keys);
        sort($named);
        if ($named !== $keys) {
            throw new \InvalidArgumentException('The order of an allocation names every part once and nothing else.');
        }
        if ($limits !== null) {
            $limited = array_keys($limits);
            sort($limited);
            if ($limited !== $keys) {
                throw new \InvalidArgumentException('The limits of an allocation name every part once and nothing else.');
            }
        }
        if ($amount->amount > 0 && max([0, ...array_values($weights)]) === 0) {
            throw new \InvalidArgumentException('An amount is divided among parts of which at least one has a weight.');
        }
    }

    /**
     * Whole numbers added, refused where the sum does not fit an integer.
     *
     * @param  array<array-key, int>  $values  The numbers, each nothing or more.
     *
     * @throws \InvalidArgumentException When the sum is too large.
     */
    private static function sum(array $values): int
    {
        $sum = 0;
        foreach ($values as $value) {
            // Every value is nothing or more, so only the largest integer can be passed.
            if ($sum > PHP_INT_MAX - $value) {
                throw new \InvalidArgumentException('An allocation adds up to more than an integer holds.');
            }
            $sum += $value;
        }

        return $sum;
    }
}
