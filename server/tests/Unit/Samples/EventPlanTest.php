<?php

declare(strict_types=1);

namespace Tests\Unit\Samples;

use Database\Fixtures\Samples\EventPlan;
use Database\Fixtures\Samples\PlannedEvent;
use Database\Fixtures\Samples\SampleSetWords;
use Database\Fixtures\Samples\SampleSize;
use PHPUnit\Framework\TestCase;

/**
 * Where the sample set's events fall ({@see EventPlan}): about 38 a month from eight weeks back to twelve
 * ahead, each row anchored on its first weekday after the day of the load, so the seven days ahead hold
 * an open night, a meeting of the welding class, the two Saturday classes and a public night; no two
 * events meet in one area, before or after a move; a clash between two rows shifts the rarer a week, and
 * one that cannot be shifted stops the plan, naming both titles.
 */
final class EventPlanTest extends TestCase
{
    /** Days of every weekday, and either side of a change of the clocks. */
    private const array DAYS = ['2026-11-14', '2026-11-16', '2026-11-17', '2026-11-18', '2026-11-19', '2026-11-20', '2026-11-22', '2027-03-05', '2027-10-30', '2027-01-31'];

    public function test_the_whole_set_holds_about_38_events_a_month_on_any_day(): void
    {
        $size = SampleSize::whole();
        foreach (self::DAYS as $day) {
            $count = array_sum(array_map(count(...), $this->plan()->plan($day, $size->weeksBack, $size->weeksAhead)));

            $this->assertGreaterThanOrEqual(175, $count, $day);
            $this->assertLessThanOrEqual(195, $count, $day);
        }
    }

    public function test_the_seven_days_ahead_hold_an_open_night_the_welding_class_the_two_saturday_classes_and_a_public_night(): void
    {
        foreach (self::DAYS as $day) {
            $plan = $this->plan()->plan($day, 8, 12);
            $from = new \DateTimeImmutable($day.' 23:59:59', new \DateTimeZone('America/New_York'));
            $until = $from->modify('+7 days');
            $ahead = static function (string $row) use ($plan, $from, $until): bool {
                foreach ($plan[$row] as $event) {
                    foreach ($event->meetings as [$start]) {
                        if ($start > $from && $start <= $until) {
                            return true;
                        }
                    }
                }

                return false;
            };

            foreach (['openMakeNight', 'introToWelding', 'woodshopSafety', 'laserOrientation', 'sewAwesome'] as $row) {
                $this->assertTrue($ahead($row), "{$row} in the week after {$day}.");
            }
        }
    }

    public function test_no_two_events_meet_in_one_area_on_any_day(): void
    {
        foreach (self::DAYS as $day) {
            $this->assertNull(EventPlan::firstClash($this->plan()->plan($day, 8, 12), SampleSetWords::EVENTS), $day);
        }
    }

    public function test_each_event_falls_in_the_span_at_its_time_of_day_where_the_organization_is(): void
    {
        $day = '2027-03-05';
        $plan = $this->plan()->plan($day, 8, 12);
        $zone = new \DateTimeZone('America/New_York');
        $from = new \DateTimeImmutable($day, $zone);

        foreach ($plan['openMakeNight'] as $event) {
            $this->assertSame('Tue 18:00', $event->start()->setTimezone($zone)->format('D H:i'), 'Across the change of the clocks too.');
            $this->assertGreaterThanOrEqual($from->modify('-8 weeks'), $event->start());
            $this->assertLessThan($from->modify('+12 weeks +1 day'), $event->start());
        }
        $this->assertCount(4, $plan['introToWelding'][0]->meetings, 'The welding class meets four Wednesdays.');
        foreach ($plan['boardGameNight'] as $event) {
            $this->assertGreaterThan((int) $event->start()->format('t') - 7, (int) $event->start()->format('j'), 'The last Saturday of its month.');
            $this->assertSame('Sat', $event->start()->format('D'));
        }
    }

    public function test_a_moved_event_holds_its_area_at_its_new_time(): void
    {
        $plan = $this->plan()->plan('2026-11-14', 8, 12);
        $moved = array_values(array_filter($plan['multimeter'], static fn (PlannedEvent $event): bool => $event->movedMeetings !== null));

        $this->assertCount(1, $moved);
        $this->assertSame('15:30', ($moved[0]->movedMeetings[0][0] ?? null)?->format('H:i'));
        $this->assertSame('10:00', $moved[0]->meetings[0][0]->format('H:i'));
    }

    public function test_a_clash_between_two_rows_shifts_the_rarer_a_week(): void
    {
        $rows = [
            'often' => ['title' => 'Often', 'area' => 'one', 'weekday' => 2, 'start' => '18:00', 'minutes' => 120, 'every' => 2],
            'once' => ['title' => 'Once', 'area' => 'one', 'weekday' => 2, 'start' => '19:00', 'minutes' => 60, 'weeks' => [0]],
        ];

        $plan = $this->plan()->plan('2026-11-14', 2, 2, $rows);

        $this->assertNull(EventPlan::firstClash($plan, $rows));
        $this->assertCount(1, $plan['once']);
        $this->assertSame('2026-11-24', $plan['once'][0]->start()->format('Y-m-d'), 'Shifted a week from the 17th.');
    }

    public function test_a_clash_that_cannot_be_shifted_stops_the_plan_naming_both_titles(): void
    {
        $rows = [
            'nightly' => ['title' => 'First run', 'area' => 'one', 'weekday' => 2, 'start' => '18:00', 'minutes' => 120, 'every' => 1, 'run' => true],
            'other' => ['title' => 'Second run', 'area' => 'one', 'weekday' => 2, 'start' => '19:00', 'minutes' => 60, 'every' => 1, 'run' => true],
        ];

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('First run and Second run');

        $this->plan()->plan('2026-11-14', 2, 2, $rows);
    }

    /**
     * The plan where the sample organization is.
     */
    private function plan(): EventPlan
    {
        return new EventPlan(new \DateTimeZone(SampleSetWords::ORGANIZATION['timeZone']));
    }
}
