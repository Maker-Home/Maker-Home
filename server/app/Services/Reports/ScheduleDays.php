<?php

declare(strict_types=1);

namespace App\Services\Reports;

use App\Enums\Reports\ReportScheduleFrequency;
use Carbon\CarbonImmutable;

/**
 * The days a report schedule is due (docs/design.md REP-5), decided here and nowhere else: every day after
 * the day it was made; weekly on the weekday it was made; monthly on the day of the month it was made,
 * or the month's last day where the month has fewer. A day it is due is sent for the period from the
 * day it was due before, by the same rule, to the day before, so the periods of its sendings follow one
 * another with no gap and no overlap. Every day is `Y-m-d`, in the organization's time zone.
 */
final class ScheduleDays
{
    /**
     * Whether a schedule is due on a day.
     *
     * @param  ReportScheduleFrequency  $frequency  How often it is sent.
     * @param  string  $madeDay  The day it was made.
     * @param  string  $day  The day asked about.
     */
    public static function isDue(ReportScheduleFrequency $frequency, string $madeDay, string $day): bool
    {
        $made = CarbonImmutable::parse($madeDay);
        $on = CarbonImmutable::parse($day);
        if ($on->lessThanOrEqualTo($made)) {
            return false;
        }

        return match ($frequency) {
            ReportScheduleFrequency::Daily => true,
            ReportScheduleFrequency::Weekly => $on->dayOfWeek === $made->dayOfWeek,
            ReportScheduleFrequency::Monthly => $on->day === min($made->day, $on->daysInMonth),
        };
    }

    /**
     * The day the schedule was due before a day it is due, by the same rule, whether or not it was made
     * by then: the start of the period that day is sent for.
     *
     * @param  ReportScheduleFrequency  $frequency  How often it is sent.
     * @param  string  $madeDay  The day it was made.
     * @param  string  $day  A day it is due.
     */
    public static function dueBefore(ReportScheduleFrequency $frequency, string $madeDay, string $day): string
    {
        $on = CarbonImmutable::parse($day);

        $before = match ($frequency) {
            ReportScheduleFrequency::Daily => $on->subDay(),
            ReportScheduleFrequency::Weekly => $on->subDays(7),
            ReportScheduleFrequency::Monthly => self::monthlyIn($on->startOfMonth()->subMonth(), CarbonImmutable::parse($madeDay)->day),
        };

        return $before->format('Y-m-d');
    }

    /**
     * The first day after a day that the schedule is due.
     *
     * @param  ReportScheduleFrequency  $frequency  How often it is sent.
     * @param  string  $madeDay  The day it was made.
     * @param  string  $after  The day after which.
     */
    public static function dueAfter(ReportScheduleFrequency $frequency, string $madeDay, string $after): string
    {
        $day = CarbonImmutable::parse(max($after, $madeDay))->addDay();
        while (! self::isDue($frequency, $madeDay, $day->format('Y-m-d'))) {
            $day = $day->addDay();
        }

        return $day->format('Y-m-d');
    }

    /**
     * Every day after one, up to and with another, that the schedule is due, the oldest first.
     *
     * @param  ReportScheduleFrequency  $frequency  How often it is sent.
     * @param  string  $madeDay  The day it was made.
     * @param  string  $after  The day after which.
     * @param  string  $upTo  The last day that may be one.
     * @return list<string>
     */
    public static function dueBetween(ReportScheduleFrequency $frequency, string $madeDay, string $after, string $upTo): array
    {
        $due = [];
        for ($day = self::dueAfter($frequency, $madeDay, $after); $day <= $upTo; $day = self::dueAfter($frequency, $madeDay, $day)) {
            $due[] = $day;
        }

        return $due;
    }

    /**
     * The period a day the schedule is due is sent for: from the day it was due before to the day
     * before this one.
     *
     * @param  ReportScheduleFrequency  $frequency  How often it is sent.
     * @param  string  $madeDay  The day it was made.
     * @param  string  $day  A day it is due.
     * @return array{0: string, 1: string} The first and the last day.
     */
    public static function periodOf(ReportScheduleFrequency $frequency, string $madeDay, string $day): array
    {
        return [self::dueBefore($frequency, $madeDay, $day), CarbonImmutable::parse($day)->subDay()->format('Y-m-d')];
    }

    /**
     * The day a monthly schedule is due in one month.
     *
     * @param  CarbonImmutable  $month  The month's first day.
     * @param  int  $dayOfMonth  The day of the month it was made.
     */
    private static function monthlyIn(CarbonImmutable $month, int $dayOfMonth): CarbonImmutable
    {
        return $month->setDay(min($dayOfMonth, $month->daysInMonth));
    }
}
