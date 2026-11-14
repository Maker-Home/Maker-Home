<?php

declare(strict_types=1);

namespace App\Support\Billing;

use App\Support\Memberships\Money;

/**
 * One prorated amount, with what it was worked from (docs/design.md PAY-42): a price for a whole term,
 * the days that term has, and the days of it the amount is for. So anyone can check the sum: the amount
 * is the price times the days over the term's days, rounded to a whole minor unit in the member's favor.
 * An amount for no days is nothing, and names no days.
 *
 * The charge line of a change of plan is the one exception, and the invoice's words say so: it is the
 * credit line plus the difference between the two plans, which is what is rounded once, so it carries
 * the credit's rounding and may be the next minor unit above its own share ({@see Proration::change()}).
 * 1000 to 2000 with 7 of 30 days left credits 234 and charges 467, where 2000 times 7 over 30 is 466.67:
 * the 233 between them is the difference, rounded once.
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
