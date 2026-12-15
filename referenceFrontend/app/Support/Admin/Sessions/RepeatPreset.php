<?php

declare(strict_types=1);

namespace App\Support\Admin\Sessions;

use App\ApiClient\Omitted;
use App\ApiClient\RecurrenceFrequency;
use App\ApiClient\RepeatSessionRequestRecurrence;

/**
 * The choices of the session forms' "Repeat" (docs/design.md EVT-15), the usual calendars' list after "Does
 * not repeat": weekly on the session's weekday, daily, every weekday, monthly on its numbered weekday, on the
 * last such weekday or on its day of the month, annually, or a custom rule the form's other fields give.
 * Each but custom is a rule of its own, worked out from the session's start ({@see RepeatStart}).
 * Every choice is drawn in this order, and those that do not fit the start are hidden ({@see fit()}).
 */
enum RepeatPreset: string
{
    /** Every week on the session's weekday. */
    case Weekly = 'weekly';

    /** Every day. */
    case Daily = 'daily';

    /** Every week on Monday to Friday. */
    case Weekdays = 'weekdays';

    /** Every month on the session's numbered weekday, such as the second Tuesday. */
    case MonthlyWeekday = 'monthlyWeekday';

    /** Every month on the session's day of the month. */
    case MonthlyDay = 'monthlyDay';

    /** Every month on the last such weekday as the session's. */
    case MonthlyLast = 'monthlyLast';

    /** Every year on the session's day. */
    case Yearly = 'yearly';

    /** The rule the form's "Repeat every", "Repeat on" and monthly choice give. */
    case Custom = 'custom';

    /**
     * The choice's words for a start, as the usual calendars say it ("Weekly on Saturday", "Monthly on
     * the second Tuesday"); with no start known, how often alone ("Weekly", "Monthly", "Annually").
     *
     * @param  ?RepeatStart  $start  The session's day; null where none is known.
     */
    public function words(?RepeatStart $start): string
    {
        return $this === self::Custom
            ? 'Custom…'
            : SessionWords::repeats(new RepeatSessionRequestRecurrence($this->frequency(), byDay: $this->byDay($start), byMonthDay: $this->byMonthDay($start)), $start?->local);
    }

    /**
     * The choice's words for a day the page reads as a start is typed, with `{weekday}`, `{day}`,
     * `{place}` and `{month}` standing for the start's weekday, day of the month, weekday's place in the
     * month and month (public/assets/formFits.js); null for a choice whose words name no day.
     */
    public function onDay(): ?string
    {
        return match ($this) {
            self::Weekly => 'Weekly on {weekday}',
            self::MonthlyWeekday => 'Monthly on the {place} {weekday}',
            self::MonthlyLast => 'Monthly on the last {weekday}',
            self::MonthlyDay => 'Monthly on day {day}',
            self::Yearly => 'Annually on {month} {day}',
            default => null,
        };
    }

    /**
     * Which days the choice fits ({@see RepeatStart::takes()}): every weekday a day from Monday to Friday,
     * a numbered weekday the first to the fourth, the day of the month a fifth weekday, where the
     * numbered weekday stands in its place otherwise, and the last such weekday that; null for every day.
     */
    public function fit(): ?string
    {
        return match ($this) {
            self::Weekdays => RepeatStart::WORKDAY,
            self::MonthlyWeekday => RepeatStart::NUMBERED,
            self::MonthlyDay => RepeatStart::FIFTH,
            self::MonthlyLast => RepeatStart::LAST,
            default => null,
        };
    }

    /**
     * The choice that stands in for this one where a start typed does not fit it; null for one that fits
     * every day.
     */
    public function instead(): ?self
    {
        return match ($this) {
            self::Weekdays => self::Weekly,
            self::MonthlyWeekday, self::MonthlyLast => self::MonthlyDay,
            self::MonthlyDay => self::MonthlyWeekday,
            default => null,
        };
    }

    /** How often the choice repeats; custom's is the form's own, and reads as weekly here. */
    public function frequency(): RecurrenceFrequency
    {
        return match ($this) {
            self::Daily => RecurrenceFrequency::Daily,
            self::Weekly, self::Weekdays, self::Custom => RecurrenceFrequency::Weekly,
            self::MonthlyWeekday, self::MonthlyLast, self::MonthlyDay => RecurrenceFrequency::Monthly,
            self::Yearly => RecurrenceFrequency::Yearly,
        };
    }

    /**
     * The weekdays the choice sends, as the standard writes them: the session's weekday, Monday to Friday,
     * or its numbered or last weekday; left out for the others.
     *
     * @param  ?RepeatStart  $start  The session's day; null leaves out what it would give.
     * @return list<string>|Omitted
     */
    public function byDay(?RepeatStart $start): array|Omitted
    {
        $day = match ($this) {
            self::Weekly => $start?->weekday,
            self::MonthlyWeekday => $start?->numberedWeekday(),
            self::MonthlyLast => $start?->lastWeekday(),
            default => null,
        };

        return match (true) {
            $this === self::Weekdays => SessionWords::WORKDAYS,
            $day !== null => [$day],
            default => Omitted::Field,
        };
    }

    /**
     * The day of the month the choice sends, the session's own for monthly on its day; left out for the
     * others.
     *
     * @param  ?RepeatStart  $start  The session's day; null leaves it out.
     * @return list<int>|Omitted
     */
    public function byMonthDay(?RepeatStart $start): array|Omitted
    {
        return $this === self::MonthlyDay && $start !== null ? [$start->day] : Omitted::Field;
    }
}
