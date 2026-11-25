<?php

declare(strict_types=1);

namespace Tests\Support\Permissions\Holders;

use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * The moment the world of the table of holders is loaded at. The sample set is dated from the clock it is
 * loaded under, its classes on days of the week, so a world loaded at the machine's moment is another world on
 * another day: a series of classes is still running on one day and over on the next, and a relationship's
 * caller is another person. The world is therefore always loaded at the same place in the week where the
 * organization is: the Tuesday of the week the clock stands in, at noon, an hour no class of the set meets at
 * and no day turns over near. The tables were measured on such a day.
 */
final class HolderClock
{
    /** The day of the week the world is loaded on, ISO: Tuesday. */
    private const int WEEKDAY = CarbonInterface::TUESDAY;

    /** The hour of that day, where the organization is. */
    private const int HOUR = 12;

    /**
     * The moment the world is loaded at, for a clock that stands at a moment.
     *
     * @param  CarbonImmutable  $now  Where the clock stands.
     * @param  \DateTimeZone  $zone  The organization's time zone.
     */
    public static function loadedAt(CarbonImmutable $now, \DateTimeZone $zone): CarbonImmutable
    {
        return $now->setTimezone($zone)->startOfWeek(CarbonInterface::MONDAY)->addDays(self::WEEKDAY - 1)->setTime(self::HOUR, 0)->utc();
    }

    /**
     * Stop the clock at the moment the world is loaded at, for the sample set, which moves the clock itself and
     * gives back a stopped one.
     *
     * @param  \DateTimeZone  $zone  The organization's time zone.
     */
    public static function stop(\DateTimeZone $zone): void
    {
        Carbon::setTestNow(self::loadedAt(CarbonImmutable::now(), $zone));
    }

    /**
     * Let the clock run on from where it stands, as a real one does, so the calls the table makes happen one
     * after the other.
     */
    public static function runOn(): void
    {
        $ahead = (int) round(((float) CarbonImmutable::now()->format('U.u') - microtime(true)) * 1_000_000);
        Carbon::setTestNow(static fn (CarbonInterface $real): CarbonInterface => $real->copy()->addMicroseconds($ahead));
    }
}
