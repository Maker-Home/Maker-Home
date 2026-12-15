<?php

declare(strict_types=1);

namespace App\Support\Calendar;

/**
 * One day in the calendar's month: the date, whether it belongs to the month shown or only fills its
 * first or last week, whether it is today, and whether a session is on.
 */
final readonly class CalendarDay
{
    /**
     * @param  \DateTimeImmutable  $date  The day, at midnight in the organization's time zone.
     * @param  bool  $inMonth  Whether it is a day of the month shown.
     * @param  bool  $today  Whether it is today, in the organization's time zone.
     * @param  bool  $on  Whether a session is on that day.
     */
    public function __construct(
        public \DateTimeImmutable $date,
        public bool $inMonth,
        public bool $today,
        public bool $on,
    ) {}

    /**
     * The id of the day's heading in the list (`calendar-day-` and the day as `Y-m-d`), which a day of the month
     * links to.
     *
     * @param  string  $prefix  The calendar's own id, so two calendars on one page keep their days apart.
     */
    public function anchor(string $prefix): string
    {
        return self::anchorOf($prefix, $this->date->format('Y-m-d'));
    }

    /**
     * The id of a day's heading in the list.
     *
     * @param  string  $prefix  The calendar's own id.
     * @param  string  $day  The day, as `Y-m-d`.
     */
    public static function anchorOf(string $prefix, string $day): string
    {
        return $prefix.'-day-'.$day;
    }
}
