<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Calendar;

use App\Enums\CalendarView;
use App\Support\Calendar\CalendarQuery;
use App\Support\Calendar\CalendarSpan;
use PHPUnit\Framework\TestCase;

/**
 * Each moment is counted from the clock, and each assertion holds for any month the clock is in.
 */
final class CalendarSpanTest extends TestCase
{
    /**
     * A day of this month, in the evening, in a zone whose clocks change.
     *
     * @param  string  $day  Which day, as PHP's relative words take it: `first day of this month`.
     */
    private static function today(string $day): \DateTimeImmutable
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('America/New_York')))->modify($day)->setTime(21, 15);
    }

    public function test_the_list_runs_from_today_to_the_end_of_the_month_while_two_weeks_are_left(): void
    {
        $today = self::today('first day of this month')->modify('+1 day');

        $span = CalendarSpan::of(new CalendarQuery, $today);

        $this->assertSame($today->format('Y-m-d'), $span->fromDay());
        $this->assertSame($today->format('Y-m-t'), $span->untilDay());
        $this->assertSame($today->modify('first day of next month')->format('Y-m-d'), $span->after?->format('Y-m-d'));
    }

    public function test_the_list_runs_on_through_the_next_month_when_fewer_than_fourteen_days_are_left(): void
    {
        $today = self::today('last day of this month')->modify('-12 days');
        $next = $today->modify('first day of next month');

        $span = CalendarSpan::of(new CalendarQuery, $today);

        $this->assertSame($today->format('Y-m-d'), $span->fromDay());
        $this->assertSame($next->format('Y-m-t'), $span->untilDay());
        $this->assertSame($next->modify('first day of next month')->format('Y-m'), $span->after?->format('Y-m'));
        $fourteenLeft = self::today('last day of this month')->modify('-13 days');
        $this->assertSame($fourteenLeft->format('Y-m-t'), CalendarSpan::of(new CalendarQuery, $fourteenLeft)->untilDay(), 'Fourteen days left is enough.');
    }

    public function test_a_month_other_than_todays_is_listed_whole(): void
    {
        $today = self::today('last day of this month')->modify('-3 days');
        $later = $today->modify('first day of next month')->modify('+2 months');

        $span = CalendarSpan::of(new CalendarQuery(month: $later->format('Y-m')), $today);

        $this->assertSame($later->format('Y-m-01'), $span->fromDay());
        $this->assertSame($later->format('Y-m-t'), $span->untilDay());
        $this->assertSame($later->modify('first day of next month')->format('Y-m'), $span->after?->format('Y-m'));
    }

    public function test_the_month_is_the_month_and_the_week_is_todays_with_no_link_after_either(): void
    {
        $today = self::today('first day of this month')->modify('+15 days');

        $month = CalendarSpan::of(new CalendarQuery(CalendarView::Month), $today);
        $week = CalendarSpan::of(new CalendarQuery(CalendarView::Week), $today);

        $this->assertSame($today->format('Y-m-01'), $month->fromDay());
        $this->assertSame($today->format('Y-m-t'), $month->untilDay());
        $this->assertNull($month->after);
        $this->assertSame('0', $week->from->format('w'));
        $this->assertSame('6', $week->until->format('w'));
        $this->assertSame(6, (int) $week->from->diff($week->until)->days);
        $this->assertLessThanOrEqual($today->format('Y-m-d'), $week->fromDay());
        $this->assertGreaterThanOrEqual($today->format('Y-m-d'), $week->untilDay());
        $this->assertNull($week->after);
    }
}
