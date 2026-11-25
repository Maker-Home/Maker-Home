<?php

declare(strict_types=1);

namespace Tests\Unit\Lists;

use App\Services\Lists\DayRanges;
use App\Services\Memberships\MembershipDays;
use App\Support\Lists\DatePreset;
use App\Support\System\SystemSettings;
use PHPUnit\Framework\TestCase;
use Tests\Support\Integrations\StoppedClock;
use Tests\Support\StaticSettings;

/**
 * A preset turned into a range of moments runs from the first moment of its first day to the first
 * moment of the day after its last, each found on its own day where the organization is
 * (docs/design.md ADM-1), so a day of a clock change is as long as it is there; and today is the
 * organization's, not UTC's.
 */
final class DayRangesTest extends TestCase
{
    /** A zone with a clock change each spring and each autumn. */
    private const string ZONE = 'America/New_York';

    public function test_the_day_the_clock_goes_forward_is_23_hours_and_the_day_it_goes_back_25(): void
    {
        $zone = new \DateTimeZone(self::ZONE);
        foreach (['2027-03-14' => 23, '2027-11-07' => 25, '2027-06-15' => 24] as $day => $hours) {
            $ranges = $this->ranges(new \DateTimeImmutable($day.' 12:00', $zone));

            [$from, $before] = $ranges->moments($this->preset('today'));

            $this->assertSame($day.' 00:00:00', $from->setTimezone($zone)->format('Y-m-d H:i:s'));
            $this->assertSame((new \DateTimeImmutable($day))->modify('+1 day')->format('Y-m-d').' 00:00:00', $before->setTimezone($zone)->format('Y-m-d H:i:s'));
            $this->assertSame($hours * 3600, $before->getTimestamp() - $from->getTimestamp(), "{$day} is {$hours} hours long there.");
        }
    }

    public function test_a_range_of_days_across_a_clock_change_ends_at_the_start_of_the_day_after_its_last(): void
    {
        $zone = new \DateTimeZone(self::ZONE);
        $ranges = $this->ranges(new \DateTimeImmutable('2027-11-20 12:00', $zone));

        [$from, $before] = $ranges->moments($this->preset('lastMonth'));

        $this->assertSame(['2027-10-01 00:00:00', '2027-11-01 00:00:00'], [$from->setTimezone($zone)->format('Y-m-d H:i:s'), $before->setTimezone($zone)->format('Y-m-d H:i:s')]);
        $this->assertSame(['2027-11-01', '2027-11-30'], $ranges->days($this->preset('thisMonth')));
    }

    public function test_today_is_the_organizations_day_though_it_is_the_next_in_utc(): void
    {
        $evening = new \DateTimeImmutable('2027-12-31 21:30', new \DateTimeZone(self::ZONE));

        $this->assertSame(['2027-12-31', '2027-12-31'], $this->ranges($evening)->days($this->preset('today')));
        $this->assertSame(['2027-12-01', '2027-12-31'], $this->ranges($evening)->days($this->preset('thisMonth')));
    }

    public function test_a_counted_preset_across_a_clock_change_runs_from_its_first_midnight_to_the_one_after_today(): void
    {
        $zone = new \DateTimeZone(self::ZONE);
        $ranges = $this->ranges(new \DateTimeImmutable('2027-11-10 12:00', $zone));

        [$from, $before] = $ranges->moments($this->preset('last2Weeks'));

        $this->assertSame(['2027-10-28 00:00:00', '2027-11-11 00:00:00'], [$from->setTimezone($zone)->format('Y-m-d H:i:s'), $before->setTimezone($zone)->format('Y-m-d H:i:s')]);
        $this->assertSame((14 * 24 + 1) * 3600, $before->getTimestamp() - $from->getTimestamp(), 'The day the clock goes back is 25 hours long.');
    }

    /**
     * A preset the test names.
     *
     * @param  string  $value  Its value.
     */
    private function preset(string $value): DatePreset
    {
        return DatePreset::tryParse($value) ?? throw new \LogicException("{$value} is no preset.");
    }

    /**
     * The ranges, with the clock stopped at a moment and the organization in the zone.
     *
     * @param  \DateTimeImmutable  $now  The moment.
     */
    private function ranges(\DateTimeImmutable $now): DayRanges
    {
        return new DayRanges(new MembershipDays(new StoppedClock($now), new StaticSettings([SystemSettings::ORGANIZATION_TIME_ZONE => self::ZONE])));
    }
}
