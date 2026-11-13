<?php

declare(strict_types=1);

namespace Tests\Unit\Memberships;

use App\Services\Memberships\MembershipDays;
use App\Support\System\SystemSettings;
use PHPUnit\Framework\TestCase;
use Tests\Support\Integrations\StoppedClock;
use Tests\Support\StaticSettings;

/**
 * The days memberships are counted in are the organization's (docs/design.md MEM-6): a moment's day is
 * the day it falls on in that zone, and a day is asked about at its own last moment, also where the
 * clock change skips its midnight.
 */
final class MembershipDaysTest extends TestCase
{
    /** A zone whose clock change skips midnight, so some of its days begin at one in the morning. */
    private const string SKIPS_MIDNIGHT = 'America/Havana';

    public function test_a_day_whose_midnight_the_clock_skips_is_asked_about_at_its_own_last_moment(): void
    {
        $zone = new \DateTimeZone(self::SKIPS_MIDNIGHT);
        $day = $this->firstDayStartingLate($zone);
        $days = new MembershipDays(new StoppedClock(new \DateTimeImmutable('now', $zone)), new StaticSettings([SystemSettings::ORGANIZATION_TIME_ZONE => self::SKIPS_MIDNIGHT]));

        $moment = $days->momentOf($day);

        $this->assertSame($day.' 23:59:59.999999', $moment->setTimezone($zone)->format('Y-m-d H:i:s.u'));
        $this->assertSame($day, $days->dayOf($moment));
    }

    public function test_a_moment_falls_on_the_organizations_day_and_today_is_asked_about_now(): void
    {
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $evening = $now->setTimezone(new \DateTimeZone('America/New_York'))->setTime(21, 30);
        $days = new MembershipDays(new StoppedClock($evening), new StaticSettings([SystemSettings::ORGANIZATION_TIME_ZONE => 'America/New_York']));

        $this->assertSame($evening->format('Y-m-d'), $days->today(), 'Half past nine in the evening there is still that day, though it is the next in UTC.');
        $this->assertSame($evening, $days->momentOf($days->today()));
    }

    /**
     * The first day after today, in a zone, that does not begin at midnight.
     *
     * @param  \DateTimeZone  $zone  The zone.
     */
    private function firstDayStartingLate(\DateTimeZone $zone): string
    {
        $day = new \DateTimeImmutable('tomorrow', $zone);
        for ($i = 0; $i < 800; $i++) {
            $start = \DateTimeImmutable::createFromFormat('!Y-m-d', $day->format('Y-m-d'), $zone);
            if ($start !== false && $start->format('H') !== '00') {
                return $day->format('Y-m-d');
            }
            $day = $day->modify('+1 day');
        }
        $this->fail('No day in the next two years of '.$zone->getName().' starts after midnight.');
    }
}
