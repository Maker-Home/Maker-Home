<?php

declare(strict_types=1);

namespace App\Support\Calendar;

use App\Enums\CalendarView;

/**
 * The days the calendar asks the server for, from what the address asks and today in the organization's
 * time zone. The list runs from today to the end of the month the small month shows, and on through the
 * next month when fewer than fourteen days of this one are left; a month other than today's is listed
 * whole. The week is the week that holds today, or the month's first week. The month is the month. The
 * list alone is followed by a link to the month after the last one listed. Nothing here reads a session.
 */
final readonly class CalendarSpan
{
    /** How a day is written to the server: the organization's day, `Y-m-d`. */
    public const string DAY = 'Y-m-d';

    /** At fewer days than this left in the month, the list runs on through the next. */
    public const int SHORT_MONTH_DAYS = 14;

    /**
     * @param  \DateTimeImmutable  $from  The first day, at midnight in the organization's time zone.
     * @param  \DateTimeImmutable  $until  The last day, at midnight in the organization's time zone.
     * @param  ?\DateTimeImmutable  $after  The first day of the month after the last one listed, which the
     *                                      list's last line leads to; null for the week and the month.
     */
    private function __construct(
        public \DateTimeImmutable $from,
        public \DateTimeImmutable $until,
        public ?\DateTimeImmutable $after,
    ) {}

    /**
     * The days an address asks for.
     *
     * @param  CalendarQuery  $query  What the address asks.
     * @param  \DateTimeImmutable  $today  Now, in the organization's time zone.
     */
    public static function of(CalendarQuery $query, \DateTimeImmutable $today): self
    {
        $month = CalendarMonth::fromAddress($query->month, $today);
        $first = $month->first;
        $last = $first->modify('last day of this month');
        if ($query->view === CalendarView::Week) {
            $week = $month->currentWeek();

            return new self($week[0]->date, $week[count($week) - 1]->date, null);
        }
        if ($query->view === CalendarView::Month) {
            return new self($first, $last, null);
        }
        $from = $first->format(CalendarMonth::ADDRESS) === $today->format(CalendarMonth::ADDRESS) ? $today->setTime(0, 0) : $first;
        $until = (int) $from->diff($last)->days + 1 < self::SHORT_MONTH_DAYS
            ? $first->modify('first day of next month')->modify('last day of this month')
            : $last;

        return new self($from, $until, $until->modify('first day of next month'));
    }

    /**
     * The first day, as the server takes it.
     */
    public function fromDay(): string
    {
        return $this->from->format(self::DAY);
    }

    /**
     * The last day, as the server takes it.
     */
    public function untilDay(): string
    {
        return $this->until->format(self::DAY);
    }
}
