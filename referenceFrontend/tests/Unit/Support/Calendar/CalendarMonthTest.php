<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Calendar;

use App\Support\Calendar\CalendarDay;
use App\Support\Calendar\CalendarMonth;
use PHPUnit\Framework\TestCase;

/**
 * Each moment is counted from the clock, and each assertion holds for any month the clock is in.
 */
final class CalendarMonthTest extends TestCase
{
    /**
     * The first of this month, in the afternoon, in a zone whose clocks change.
     */
    private static function first(): \DateTimeImmutable
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('America/New_York')))->modify('first day of this month')->setTime(15, 30);
    }

    public function test_a_month_is_whole_weeks_from_sunday_with_the_days_beside_it(): void
    {
        foreach (range(0, 11) as $months) {
            $first = self::first()->modify('+'.$months.' months');
            $month = CalendarMonth::of($first->modify('+9 days'), $first);

            $days = array_merge(...$month->weeks);
            foreach ($month->weeks as $week) {
                $this->assertCount(7, $week);
                $this->assertSame('0', $week[0]->date->format('w'));
            }
            $inMonth = array_values(array_filter($days, static fn (CalendarDay $day): bool => $day->inMonth));
            $this->assertCount((int) $first->format('t'), $inMonth);
            $this->assertSame($first->format('Y-m-01'), $inMonth[0]->date->format('Y-m-d'));
            $this->assertSame((int) $first->format('w'), array_search($inMonth[0], $days, true));
            $this->assertSame('6', $days[count($days) - 1]->date->format('w'));
            $this->assertLessThan(7, count($days) - 1 - array_search($inMonth[count($inMonth) - 1], $days, true));
            $this->assertSame('00:00', $days[0]->date->format('H:i'));
        }
    }

    public function test_today_and_the_days_with_something_on_are_marked(): void
    {
        $today = self::first()->modify('+9 days');
        $month = CalendarMonth::of($today, $today, [$today->format('Y-m-d'), $today->modify('+2 days')->format('Y-m-d')]);

        $days = array_merge(...$month->weeks);
        $marked = array_values(array_filter($days, static fn (CalendarDay $day): bool => $day->today));
        $on = array_map(static fn (CalendarDay $day): string => $day->date->format('j'), array_values(array_filter($days, static fn (CalendarDay $day): bool => $day->on)));

        $this->assertCount(1, $marked);
        $this->assertSame($today->format('Y-m-d'), $marked[0]->date->format('Y-m-d'));
        $this->assertSame(['10', '12'], $on);
        $this->assertSame('calendar-day-'.$today->format('Y-m-d'), $marked[0]->anchor('calendar'));
    }

    public function test_the_month_says_its_name_and_the_months_beside_it(): void
    {
        $today = self::first();
        $month = CalendarMonth::of($today, $today);

        $this->assertSame($today->format('F Y'), $month->title());
        $this->assertSame($today->format('Y-m'), $month->address());
        $this->assertSame($today->modify('-1 month')->format('Y-m'), $month->previous());
        $this->assertSame($today->modify('+1 month')->format('Y-m'), $month->next());
        $this->assertSame($today->modify('-1 month')->format('F Y'), $month->previousTitle());
        $this->assertSame($today->modify('+1 month')->format('F Y'), $month->nextTitle());
    }

    public function test_the_last_day_of_a_long_month_counts_to_the_month_after_by_its_first(): void
    {
        foreach (range(0, 11) as $months) {
            $today = self::first()->modify('+'.$months.' months')->modify('last day of this month');
            $month = CalendarMonth::of($today, $today);

            $this->assertSame($today->modify('first day of next month')->format('Y-m'), $month->next());
            $this->assertSame($today->modify('first day of previous month')->format('Y-m'), $month->previous());
        }
    }

    public function test_an_address_names_its_month_and_anything_else_is_todays(): void
    {
        $today = self::first();
        $later = $today->modify('+3 months');

        $this->assertSame($later->format('Y-m'), CalendarMonth::fromAddress($later->format('Y-m'), $today)->address());
        foreach ([null, '', 'soon', $today->format('Y').'-13', $today->format('Y-m').'-01', $today->format('Y').'-5'] as $address) {
            $this->assertSame($today->format('Y-m'), CalendarMonth::fromAddress($address, $today)->address(), (string) $address);
        }
    }

    public function test_the_week_is_the_one_that_holds_today_or_the_first(): void
    {
        $today = self::first()->modify('+9 days');

        $week = CalendarMonth::of($today, $today)->currentWeek();
        $this->assertContains($today->format('Y-m-d'), array_map(static fn (CalendarDay $day): string => $day->date->format('Y-m-d'), $week));

        $elsewhere = CalendarMonth::of($today->modify('+2 months'), $today);
        $this->assertSame($elsewhere->weeks[0], $elsewhere->currentWeek());
    }
}
