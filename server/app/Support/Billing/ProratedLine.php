<?php

declare(strict_types=1);

namespace App\Support\Billing;

use App\Support\Memberships\Money;

/**
 * One prorated amount, with what it was worked from (docs/design.md PAY-42): a price for a whole term,
 * the days that term has, and the days of it the amount is for. So anyone can check the sum: the amount
 * is the price times the days over the term's days, rounded to a whole minor unit in the member's favor.
 * An amount for no days is nothing, and names no days.
 */
final readonly class ProratedLine
{
    /**
     * @param  Money  $amount  The amount, a whole count of minor units, never below nothing.
     * @param  Money  $termPrice  The price of the whole term it was worked from.
     * @param  int  $termDays  How many days that term has.
     * @param  int  $days  How many of them the amount is for.
     * @param  ?string  $firstDay  The first of those days, `Y-m-d`; null for none.
     * @param  ?string  $lastDay  The last of those days, `Y-m-d`; null for none.
     */
    public function __construct(
        public Money $amount,
        public Money $termPrice,
        public int $termDays,
        public int $days,
        public ?string $firstDay,
        public ?string $lastDay,
    ) {}
}
