<?php

declare(strict_types=1);

namespace App\Support\Admin\Events;

/**
 * How a monthly repeat falls, the event forms' custom choices for months (docs/design.md EVT-15): on the
 * first meeting's day of the month, on its numbered weekday, or on the last such weekday of the month.
 * Each is drawn, and those that do not fit the start are hidden ({@see RepeatStart::takes()}), as
 * {@see RepeatPreset}'s are.
 */
enum MonthlyRepeat: string
{
    /** On the first meeting's day of the month, such as day 15: sent as `byMonthDay`. */
    case Day = 'day';

    /** On the first meeting's numbered weekday, such as the second Tuesday: sent as `byDay`, `2TU`. */
    case Weekday = 'weekday';

    /** On the last such weekday of the month, such as the last Friday: sent as `byDay`, `-1FR`. */
    case Last = 'last';

    /**
     * The choice's words for a start ("Monthly on day 10", "Monthly on the second Tuesday"); with no
     * start known, "Monthly" alone.
     *
     * @param  ?RepeatStart  $start  The first meeting's day; null where none is known.
     */
    public function words(?RepeatStart $start): string
    {
        $weekday = match ($this) {
            self::Weekday => $start?->numberedWeekday(),
            self::Last => $start?->lastWeekday(),
            self::Day => null,
        };

        return match (true) {
            $start === null => 'Monthly',
            $this === self::Day => 'Monthly on day '.$start->day,
            $weekday === null => 'Monthly',
            default => 'Monthly on the '.EventWords::numberedWeekday($weekday),
        };
    }

    /**
     * The choice's words for a day the page reads as a start is typed, as {@see RepeatPreset::onDay()}
     * says them.
     */
    public function onDay(): string
    {
        return match ($this) {
            self::Day => 'Monthly on day {day}',
            self::Weekday => 'Monthly on the {place} {weekday}',
            self::Last => 'Monthly on the last {weekday}',
        };
    }

    /**
     * Which days the choice fits ({@see RepeatStart::takes()}): the numbered weekday the first to the
     * fourth, the last such weekday that; null for the day of the month, which fits every day.
     */
    public function fit(): ?string
    {
        return match ($this) {
            self::Day => null,
            self::Weekday => RepeatStart::NUMBERED,
            self::Last => RepeatStart::LAST,
        };
    }

    /**
     * The choice that stands in for this one where a start typed does not fit it: the day of the month.
     */
    public function instead(): ?self
    {
        return $this === self::Day ? null : self::Day;
    }
}
