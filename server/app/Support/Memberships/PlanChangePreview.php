<?php

declare(strict_types=1);

namespace App\Support\Memberships;

use App\Enums\Memberships\PlanChangeTimeframe;
use App\Models\Memberships\Plan;
use App\Models\People\Person;
use App\Support\Ledger\PricedLine;

/**
 * What a change of a membership's plan would do, written nowhere (docs/design.md PAY-39): the plan it moves
 * from and to, whether it takes effect now or on the next billing day, that day, the two priced lines of a
 * change made at once, the next renewal and its price, and who pays.
 */
final readonly class PlanChangePreview
{
    /**
     * @param  Plan  $from  The plan the membership is on today.
     * @param  Plan  $to  The plan it would move to.
     * @param  PlanChangeTimeframe  $timeframe  Now or on the next billing day.
     * @param  string  $effectiveOn  The day it would take effect, `Y-m-d`: today, or the next billing day.
     * @param  ?list<PricedLine>  $lines  For a change made at once, the credit for the old plan's days still
     *                                    to come and the charge for the new plan over the same days, in that
     *                                    order; null for one on the next billing day, which charges nothing now.
     * @param  string  $renewalOn  The next billing day, `Y-m-d`.
     * @param  Money  $renewalPrice  The new plan's price for one term, before tax.
     * @param  Person  $payer  Who pays for the membership.
     */
    public function __construct(
        public Plan $from,
        public Plan $to,
        public PlanChangeTimeframe $timeframe,
        public string $effectiveOn,
        public ?array $lines,
        public string $renewalOn,
        public Money $renewalPrice,
        public Person $payer,
    ) {}

    /**
     * What it charges now, with tax: the two lines added up; nothing for a change on the next billing day.
     */
    public function dueNow(): int
    {
        $due = 0;
        foreach ($this->lines ?? [] as $line) {
            $due += $line->total()->amount;
        }

        return $due;
    }
}
