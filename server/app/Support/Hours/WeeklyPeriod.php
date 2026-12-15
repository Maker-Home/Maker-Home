<?php

declare(strict_types=1);

namespace App\Support\Hours;

use App\Enums\SessionRequests\Weekday;

/**
 * One period of a week's hours (docs/design.md ACC-16): a day, and the minute of that day it opens and the
 * minute it closes, in wall-clock time in the organization's time zone. It opens at `00:00` to `23:59` and
 * closes after it opens, at `00:01` to `24:00`, where `24:00` is the end of the day. A period past midnight
 * is two, one on each day. Read and written as `HH:MM` in 24-hour time, and kept as minutes of the day.
 */
final readonly class WeeklyPeriod
{
    /** The minutes in a day: `24:00`, the latest a period closes. */
    public const int MINUTES_A_DAY = 1440;

    /**
     * @param  Weekday  $dayOfWeek  The day.
     * @param  int  $opensMinute  The minute of the day it opens, 0 to 1439.
     * @param  int  $closesMinute  The minute of the day it closes, after it opens, 1 to 1440.
     *
     * @throws \InvalidArgumentException When the minutes are not a period of one day, which a period read
     *                                   from what was checked or stored never is.
     */
    public function __construct(
        public Weekday $dayOfWeek,
        public int $opensMinute,
        public int $closesMinute,
    ) {
        if ($opensMinute < 0 || $closesMinute > self::MINUTES_A_DAY || $closesMinute <= $opensMinute) {
            throw new \InvalidArgumentException("{$opensMinute} to {$closesMinute} is not a period of one day.");
        }
    }

    /**
     * When it opens, as `HH:MM`.
     */
    public function opens(): string
    {
        return self::text($this->opensMinute);
    }

    /**
     * When it closes, as `HH:MM`, `24:00` for the end of the day.
     */
    public function closes(): string
    {
        return self::text($this->closesMinute);
    }

    /**
     * The minute of the day a time as `HH:MM` stands for, or null where it is not of that form or not in
     * the day. `24:00` is the end of the day.
     *
     * @param  string  $time  The time as sent.
     */
    public static function minuteOf(string $time): ?int
    {
        if (preg_match('/^([01]\d|2[0-4]):([0-5]\d)$/', $time, $parts) !== 1) {
            return null;
        }
        $minute = (int) $parts[1] * 60 + (int) $parts[2];

        return $minute > self::MINUTES_A_DAY ? null : $minute;
    }

    /**
     * A minute of the day as `HH:MM`.
     *
     * @param  int  $minute  The minute, 0 to 1440.
     */
    private static function text(int $minute): string
    {
        return sprintf('%02d:%02d', intdiv($minute, 60), $minute % 60);
    }
}
