<?php

declare(strict_types=1);

namespace Tests\Unit\Reports;

use App\Enums\Reports\ReportScheduleFrequency;
use App\Services\Reports\ScheduleDays;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

/**
 * The days a report schedule is due and the period each is sent for (docs/design.md REP-5): over a year
 * of sendings, made on a day the months all have, on the last day of a long month and of the short one,
 * and on the day after, every period starts the day after the one before ended, and none skips a day or
 * counts one twice.
 */
final class ScheduleDaysTest extends TestCase
{
    public function test_a_year_of_daily_weekly_and_monthly_sendings_leaves_no_gap_and_no_overlap(): void
    {
        $now = CarbonImmutable::now();
        $madeDays = [
            $now->startOfMonth()->addDays(14),
            $now->startOfYear()->endOfMonth(),
            $now->startOfYear()->addMonth()->endOfMonth(),
            $now->startOfYear()->addMonths(2)->startOfMonth(),
            $now->startOfYear()->addMonths(4)->setDay(29),
        ];
        foreach ($madeDays as $made) {
            $madeDay = $made->format('Y-m-d');
            $end = $made->addYear();
            $days = (int) $made->diffInDays($end);
            foreach (['daily' => $days, 'weekly' => intdiv($days, 7), 'monthly' => 12] as $frequency => $expected) {
                $due = ScheduleDays::dueBetween(ReportScheduleFrequency::from($frequency), $madeDay, $madeDay, $end->format('Y-m-d'));
                $this->assertCount($expected, $due, "{$frequency} from {$madeDay}");
                $previous = $madeDay;
                foreach ($due as $day) {
                    $this->assertTrue(ScheduleDays::isDue(ReportScheduleFrequency::from($frequency), $madeDay, $day));
                    [$from, $to] = ScheduleDays::periodOf(ReportScheduleFrequency::from($frequency), $madeDay, $day);
                    $this->assertSame(CarbonImmutable::parse($day)->subDay()->format('Y-m-d'), $to, 'A day is sent up to the day before.');
                    $this->assertSame($previous, $from, "{$frequency} from {$madeDay}: the period sent on {$day} starts where the last one ended.");
                    $previous = $day;
                }
            }
        }
    }

    public function test_a_monthly_schedule_made_on_a_long_months_last_day_is_due_on_each_months_last_day_and_never_on_its_made_day(): void
    {
        $made = CarbonImmutable::now()->startOfYear()->endOfMonth()->startOfDay();
        $madeDay = $made->format('Y-m-d');
        $february = $made->addDay()->endOfMonth()->format('Y-m-d');

        $this->assertFalse(ScheduleDays::isDue(ReportScheduleFrequency::Monthly, $madeDay, $madeDay));
        $this->assertSame($february, ScheduleDays::dueAfter(ReportScheduleFrequency::Monthly, $madeDay, $madeDay));
        $this->assertSame([$madeDay, CarbonImmutable::parse($february)->subDay()->format('Y-m-d')], ScheduleDays::periodOf(ReportScheduleFrequency::Monthly, $madeDay, $february));
        $this->assertSame($made->addDays(7)->format('Y-m-d'), ScheduleDays::dueAfter(ReportScheduleFrequency::Weekly, $madeDay, $made->subDays(3)->format('Y-m-d')), 'A day before it was made counts from the day it was made.');
    }
}
