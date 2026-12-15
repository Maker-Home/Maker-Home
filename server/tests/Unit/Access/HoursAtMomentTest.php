<?php

declare(strict_types=1);

namespace Tests\Unit\Access;

use App\Enums\SessionRequests\Weekday;
use App\Support\Access\HoursAtMoment;
use App\Support\Hours\WeeklyHours;
use App\Support\Hours\WeeklyPeriod;
use PHPUnit\Framework\TestCase;

/**
 * Weekly hours at a moment (docs/design.md ACC-16, ACC-2 step 4): a period holds on the organization's wall
 * clock from the minute it opens up to, but not including, the minute it closes, `24:00` being the next
 * midnight; a night written as two periods holds across midnight; every one of several hours must hold,
 * and none at all is every hour; the next opening is the earliest moment within 7 days at which they all
 * hold, or none; and the two days a year the clock changes are decided by the wall clock, the hour skipped
 * never shown, the hour repeated inside or outside both times.
 */
final class HoursAtMomentTest extends TestCase
{
    private \DateTimeZone $zone;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->zone = new \DateTimeZone('America/New_York');
    }

    public function test_a_period_holds_from_the_minute_it_opens_up_to_but_not_including_the_minute_it_closes(): void
    {
        $monday = $this->monday();
        $hours = [self::hours([Weekday::Monday, 9 * 60, 17 * 60])];
        $expected = [
            ['08:59:59', false],
            ['09:00:00', true],
            ['12:00:00', true],
            ['16:59:59', true],
            ['17:00:00', false],
        ];

        foreach ($expected as [$time, $inside]) {
            $this->assertSame($inside, HoursAtMoment::inside($this->at($monday, $time), $hours, $this->zone), $time);
        }
        $this->assertFalse(HoursAtMoment::inside($this->at($monday->modify('+1 day'), '12:00'), $hours, $this->zone), 'Another weekday.');
    }

    public function test_a_period_that_closes_at_24_00_holds_to_midnight_and_a_night_is_two_periods(): void
    {
        $monday = $this->monday();
        $tuesday = $monday->modify('+1 day');
        $night = [self::hours([Weekday::Monday, 22 * 60, WeeklyPeriod::MINUTES_A_DAY], [Weekday::Tuesday, 0, 6 * 60])];

        $this->assertFalse(HoursAtMoment::inside($this->at($monday, '21:59'), $night, $this->zone));
        $this->assertTrue(HoursAtMoment::inside($this->at($monday, '22:00'), $night, $this->zone));
        $this->assertTrue(HoursAtMoment::inside($this->at($monday, '23:59:59'), $night, $this->zone), 'Up to midnight.');
        $this->assertTrue(HoursAtMoment::inside($this->at($tuesday, '00:00'), $night, $this->zone), 'Across it.');
        $this->assertTrue(HoursAtMoment::inside($this->at($tuesday, '05:59'), $night, $this->zone));
        $this->assertFalse(HoursAtMoment::inside($this->at($tuesday, '06:00'), $night, $this->zone));
        $this->assertFalse(HoursAtMoment::inside($this->at($tuesday, '23:00'), $night, $this->zone), 'Tuesday night is not Monday night.');
    }

    public function test_every_one_of_several_hours_must_hold_and_none_at_all_is_every_hour(): void
    {
        $monday = $this->monday();
        $plan = self::hours([Weekday::Monday, 9 * 60, 17 * 60]);
        $area = self::hours([Weekday::Monday, 12 * 60, 20 * 60]);

        $this->assertFalse(HoursAtMoment::inside($this->at($monday, '10:00'), [$plan, $area], $this->zone));
        $this->assertTrue(HoursAtMoment::inside($this->at($monday, '13:00'), [$plan, $area], $this->zone));
        $this->assertFalse(HoursAtMoment::inside($this->at($monday, '18:00'), [$plan, $area], $this->zone));
        $this->assertTrue(HoursAtMoment::inside($this->at($monday, '03:00'), [WeeklyHours::none()], $this->zone));
        $this->assertTrue(HoursAtMoment::inside($this->at($monday, '03:00'), [], $this->zone));
        $this->assertTrue(HoursAtMoment::inside($this->at($monday, '10:00'), [WeeklyHours::none(), $plan], $this->zone));
    }

    public function test_the_next_opening_is_the_earliest_moment_within_seven_days_at_which_all_hold(): void
    {
        $monday = $this->monday();
        $plan = self::hours([Weekday::Monday, 9 * 60, 17 * 60], [Weekday::Wednesday, 9 * 60, 17 * 60]);
        $area = self::hours([Weekday::Monday, 12 * 60, 20 * 60], [Weekday::Wednesday, 8 * 60, 10 * 60]);

        $this->assertEquals($this->at($monday, '09:00'), HoursAtMoment::nextOpening($this->at($monday, '07:00'), [$plan], $this->zone), 'Later the same day.');
        $this->assertEquals($this->at($monday, '12:00'), HoursAtMoment::nextOpening($this->at($monday, '07:00'), [$plan, $area], $this->zone), 'Where the later of the two opens.');
        $this->assertEquals($this->at($monday->modify('+2 days'), '09:00'), HoursAtMoment::nextOpening($this->at($monday, '17:00'), [$plan, $area], $this->zone), 'Another day.');
        $this->assertEquals($this->at($monday->modify('+7 days'), '12:00'), HoursAtMoment::nextOpening($this->at($monday->modify('+2 days'), '10:00'), [$plan, $area], $this->zone), 'Round the week.');
        $this->assertEquals($this->at($monday, '13:00'), HoursAtMoment::nextOpening($this->at($monday, '13:00'), [$plan, $area], $this->zone), 'The moment itself where all hold at it.');
        $this->assertSame('UTC', HoursAtMoment::nextOpening($this->at($monday, '07:00')->setTimezone(new \DateTimeZone('UTC')), [$plan], $this->zone)?->getTimezone()->getName(), 'In the zone of the moment asked about.');
    }

    public function test_the_next_opening_seven_days_on_is_found_and_none_is_where_they_never_hold_together(): void
    {
        $monday = $this->monday();
        $plan = self::hours([Weekday::Monday, 9 * 60, 10 * 60]);

        $this->assertEquals($this->at($monday->modify('+7 days'), '09:00'), HoursAtMoment::nextOpening($this->at($monday, '09:00:01')->modify('+1 hour'), [$plan], $this->zone));
        $this->assertNull(HoursAtMoment::nextOpening($this->at($monday, '11:00'), [$plan, self::hours([Weekday::Monday, 10 * 60, 11 * 60])], $this->zone), 'Periods that touch never hold together.');
        $this->assertNull(HoursAtMoment::nextOpening($this->at($monday, '11:00'), [$plan, self::hours([Weekday::Tuesday, 9 * 60, 10 * 60])], $this->zone));
    }

    public function test_on_the_day_the_clock_goes_forward_the_hour_it_skips_is_never_shown(): void
    {
        $change = $this->change(true);
        $day = $change->setTimezone($this->zone);
        $weekday = self::weekdayOf($day);
        $beforeChange = $change->modify('-1 minute');
        $this->assertSame('01:59', $beforeChange->setTimezone($this->zone)->format('H:i'));
        $this->assertSame('03:00', $day->format('H:i'));

        $skipped = [self::hours([$weekday, 2 * 60, 3 * 60])];
        $this->assertFalse(HoursAtMoment::inside($beforeChange, $skipped, $this->zone));
        $this->assertFalse(HoursAtMoment::inside($change, $skipped, $this->zone), 'Two to three is never shown that day.');
        $this->assertEquals($change->modify('+7 days')->modify('-1 hour'), HoursAtMoment::nextOpening($beforeChange, $skipped, $this->zone), 'It opens the next week, at two on the clock.');

        $intoIt = [self::hours([$weekday, 2 * 60 + 30, 5 * 60])];
        $this->assertTrue(HoursAtMoment::inside($change, $intoIt, $this->zone), 'At three the clock shows a time inside half past two to five.');
        $this->assertEquals($change, HoursAtMoment::nextOpening($beforeChange, $intoIt, $this->zone), 'It opens the moment the clock jumps into it.');

        $daytime = [self::hours([$weekday, 9 * 60, 17 * 60])];
        $nine = new \DateTimeImmutable($day->format('Y-m-d').' 09:00', $this->zone);
        $this->assertTrue(HoursAtMoment::inside($nine, $daytime, $this->zone));
        $this->assertFalse(HoursAtMoment::inside($nine->modify('-1 second'), $daytime, $this->zone));
        $this->assertEquals($nine, HoursAtMoment::nextOpening($change, $daytime, $this->zone), 'Nine on the clock.');
        $this->assertSame(6 * 3600, $nine->getTimestamp() - $change->getTimestamp(), 'Six hours after three, as the clock shows it.');
    }

    public function test_on_the_day_the_clock_goes_back_the_hour_it_repeats_is_inside_both_times_or_neither(): void
    {
        $change = $this->change(false);
        $day = $change->setTimezone($this->zone);
        $weekday = self::weekdayOf($day);
        $firstQuarterToTwo = $change->modify('-15 minutes');
        $secondQuarterPastOne = $change->modify('+15 minutes');
        $secondQuarterToTwo = $change->modify('+45 minutes');
        $this->assertSame(['01:45', '01:15', '01:45'], array_map(fn (\DateTimeImmutable $at): string => $at->setTimezone($this->zone)->format('H:i'), [$firstQuarterToTwo, $secondQuarterPastOne, $secondQuarterToTwo]));

        $late = [self::hours([$weekday, 60 + 30, 2 * 60])];
        $this->assertTrue(HoursAtMoment::inside($firstQuarterToTwo, $late, $this->zone));
        $this->assertTrue(HoursAtMoment::inside($secondQuarterToTwo, $late, $this->zone), 'The same time on the clock, the second time.');
        $this->assertFalse(HoursAtMoment::inside($secondQuarterPastOne, $late, $this->zone));
        $this->assertEquals($change->modify('+30 minutes'), HoursAtMoment::nextOpening($secondQuarterPastOne, $late, $this->zone), 'Half past one shown the second time.');

        $early = [self::hours([$weekday, 60, 60 + 30])];
        $this->assertFalse(HoursAtMoment::inside($firstQuarterToTwo, $early, $this->zone));
        $this->assertTrue(HoursAtMoment::inside($secondQuarterPastOne, $early, $this->zone));
        $this->assertEquals($change, HoursAtMoment::nextOpening($firstQuarterToTwo, $early, $this->zone), 'One shown again as the clock goes back.');
        $this->assertEquals($change->modify('+7 days'), HoursAtMoment::nextOpening($secondQuarterToTwo, $early, $this->zone), 'Past both, it opens the next week, at one on the clock.');
    }

    /**
     * A Monday at midnight on the organization's clock, a while after a fixed moment.
     */
    private function monday(): \DateTimeImmutable
    {
        return (new \DateTimeImmutable('@2000000000'))->setTimezone($this->zone)->modify('next monday')->setTime(0, 0);
    }

    /**
     * A moment on a day, at a time on the organization's clock.
     *
     * @param  \DateTimeImmutable  $day  The day.
     * @param  string  $time  The time, `HH:MM` or `HH:MM:SS`.
     */
    private function at(\DateTimeImmutable $day, string $time): \DateTimeImmutable
    {
        return new \DateTimeImmutable($day->format('Y-m-d').' '.$time, $this->zone);
    }

    /**
     * The first moment the clock goes forward, or back, in the year after a fixed moment.
     *
     * @param  bool  $forward  Whether forward.
     */
    private function change(bool $forward): \DateTimeImmutable
    {
        $from = 2000000000;
        $transitions = $this->zone->getTransitions($from, $from + 366 * 86400);
        foreach (array_slice($transitions, 1) as $transition) {
            if ($transition['isdst'] === $forward) {
                return new \DateTimeImmutable('@'.$transition['ts']);
            }
        }
        $this->fail('The zone changes its clock every year.');
    }

    /**
     * The weekday of a moment as it shows it.
     *
     * @param  \DateTimeImmutable  $at  The moment.
     */
    private static function weekdayOf(\DateTimeImmutable $at): Weekday
    {
        return Weekday::from(strtolower($at->format('l')));
    }

    /**
     * Hours of some periods.
     *
     * @param  array{0: Weekday, 1: int, 2: int}  ...$periods  Each period's day and the minutes it opens and closes.
     */
    private static function hours(array ...$periods): WeeklyHours
    {
        return WeeklyHours::of(array_map(static fn (array $period): WeeklyPeriod => new WeeklyPeriod($period[0], $period[1], $period[2]), array_values($periods)));
    }
}
