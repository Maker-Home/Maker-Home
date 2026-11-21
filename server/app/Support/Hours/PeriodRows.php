<?php

declare(strict_types=1);

namespace App\Support\Hours;

use App\Models\Areas\AreaHoursPeriod;
use App\Models\Memberships\PlanHoursPeriod;

/**
 * The rows of a plan's or an area's weekly hours, replaced whole (docs/design.md ACC-16): a row whose period is
 * sent again is kept as it is, every other row is deleted, and each period not there yet is added, so a set
 * that changes nothing writes nothing.
 */
final readonly class PeriodRows
{
    /**
     * Replace the rows with the periods of some hours, inside the caller's transaction, the owner's row held.
     *
     * @template TRow of PlanHoursPeriod|AreaHoursPeriod
     *
     * @param  array<int, TRow>  $rows  The owner's rows, taken for update.
     * @param  WeeklyHours  $hours  The hours it has from now.
     * @param  \Closure(WeeklyPeriod): TRow  $made  A new row for a period.
     */
    public static function replace(array $rows, WeeklyHours $hours, \Closure $made): void
    {
        $given = [];
        foreach ($hours->all() as $period) {
            $given[self::key($period)] = $period;
        }
        foreach ($rows as $row) {
            $key = self::key($row->period());
            if (isset($given[$key])) {
                unset($given[$key]);

                continue;
            }
            $row->delete();
        }
        foreach ($given as $period) {
            $made($period)->save();
        }
    }

    /**
     * What tells one period from another.
     *
     * @param  WeeklyPeriod  $period  The period.
     */
    private static function key(WeeklyPeriod $period): string
    {
        return $period->dayOfWeek->value.':'.$period->opensMinute.':'.$period->closesMinute;
    }
}
