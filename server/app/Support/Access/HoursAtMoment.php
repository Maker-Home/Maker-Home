<?php

declare(strict_types=1);

namespace App\Support\Access;

use App\Enums\SessionRequests\Weekday;
use App\Services\Access\AccessDecision;
use App\Support\Hours\WeeklyHours;
use App\Support\Hours\WeeklyPeriod;

/**
 * Weekly hours worked out at a moment (docs/design.md ACC-16, ACC-2 step 4), read by {@see AccessDecision}
 * alone. A period holds on the wall clock in the organization's time zone: on its weekday, from the minute
 * it opens up to, but not including, the minute it closes, `24:00` being the next midnight. The moment is
 * read as that clock shows it, so on the day the clock goes forward the hour it skips is never shown, and on
 * the day it goes back the hour it repeats is inside a period both times or neither. Hours with no period
 * hold at every moment. Nothing is worked out ahead and kept (P6).
 */
final readonly class HoursAtMoment
{
    /** How many days ahead the next opening is looked for. */
    public const int LOOK_AHEAD_DAYS = 7;

    /** The seconds in {@see LOOK_AHEAD_DAYS} days. */
    private const int LOOK_AHEAD_SECONDS = self::LOOK_AHEAD_DAYS * 86400;

    /**
     * Whether a moment is inside every one of some hours.
     *
     * @param  \DateTimeImmutable  $at  The moment.
     * @param  list<WeeklyHours>  $hours  The hours; one with no period holds at every moment.
     * @param  \DateTimeZone  $zone  The organization's time zone.
     */
    public static function inside(\DateTimeImmutable $at, array $hours, \DateTimeZone $zone): bool
    {
        $local = $at->setTimezone($zone);
        $day = Weekday::from(strtolower($local->format('l')));
        $minute = (int) $local->format('G') * 60 + (int) $local->format('i');
        foreach ($hours as $one) {
            if ($one->isEmpty()) {
                continue;
            }
            $holds = false;
            foreach ($one->all() as $period) {
                if ($period->dayOfWeek === $day && $period->opensMinute <= $minute && $minute < $period->closesMinute) {
                    $holds = true;

                    break;
                }
            }
            if (! $holds) {
                return false;
            }
        }

        return true;
    }

    /**
     * The earliest moment within {@see LOOK_AHEAD_DAYS} days after a moment at which every one of some
     * hours holds: the moment itself where they hold at it. They begin to hold together only where one of
     * them begins to, so the moments looked at, in order, are every moment within the days at which the
     * wall clock shows a period's opening, both where the clock goes back and shows it twice, and every
     * moment the clock changes, at which it may jump into a period whose opening it skipped.
     *
     * @param  \DateTimeImmutable  $at  The moment.
     * @param  list<WeeklyHours>  $hours  The hours; one with no period holds at every moment.
     * @param  \DateTimeZone  $zone  The organization's time zone.
     * @return ?\DateTimeImmutable The moment, in the time zone of `$at`; null where they do not all hold at any moment within the days.
     */
    public static function nextOpening(\DateTimeImmutable $at, array $hours, \DateTimeZone $zone): ?\DateTimeImmutable
    {
        if (self::inside($at, $hours, $zone)) {
            return $at;
        }
        $from = $at->getTimestamp();
        $until = $from + self::LOOK_AHEAD_SECONDS;
        $transitions = $zone->getTransitions($from, $until);
        $offsets = [];
        $moments = [];
        foreach ($transitions as $index => $transition) {
            $offsets[$transition['offset']] = $transition['offset'];
            if ($index > 0) {
                $moments[] = $transition['ts'];
            }
        }
        $utc = new \DateTimeZone('UTC');
        $lastDay = (new \DateTimeImmutable('@'.$until))->setTimezone($zone)->format('Y-m-d');
        for ($day = $at->setTimezone($zone)->setTime(0, 0); $day->format('Y-m-d') <= $lastDay; $day = $day->modify('+1 day')) {
            $date = $day->format('Y-m-d');
            $weekday = Weekday::from(strtolower($day->format('l')));
            foreach ($hours as $one) {
                foreach ($one->all() as $period) {
                    if ($period->dayOfWeek === $weekday) {
                        array_push($moments, ...self::momentsShowing($date, $period, $offsets, $zone, $utc));
                    }
                }
            }
        }
        $moments = array_values(array_unique(array_filter($moments, static fn (int $moment): bool => $moment > $from && $moment <= $until)));
        sort($moments);
        foreach ($moments as $moment) {
            $candidate = (new \DateTimeImmutable('@'.$moment))->setTimezone($at->getTimezone());
            if (self::inside($candidate, $hours, $zone)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Every moment at which the wall clock shows a period's opening on a day: none where the clock skips
     * it, two where the clock goes back over it.
     *
     * @param  string  $date  The day, `Y-m-d`.
     * @param  WeeklyPeriod  $period  The period.
     * @param  array<int, int>  $offsets  Every offset from UTC the zone has over the days looked at, in seconds.
     * @param  \DateTimeZone  $zone  The organization's time zone.
     * @param  \DateTimeZone  $utc  UTC.
     * @return list<int> The moments, as Unix timestamps.
     */
    private static function momentsShowing(string $date, WeeklyPeriod $period, array $offsets, \DateTimeZone $zone, \DateTimeZone $utc): array
    {
        $shown = $date.' '.$period->opens();
        $wall = (new \DateTimeImmutable($shown, $utc))->getTimestamp();
        $moments = [];
        foreach ($offsets as $offset) {
            $moment = $wall - $offset;
            if ((new \DateTimeImmutable('@'.$moment))->setTimezone($zone)->format('Y-m-d H:i') === $shown) {
                $moments[] = $moment;
            }
        }

        return $moments;
    }
}
