<?php

declare(strict_types=1);

namespace App\Support\Admin\Events;

use App\ApiClient\Omitted;
use App\ApiClient\RecurrenceFrequency;
use App\ApiClient\RepeatEventRequestRecurrence;

/**
 * The choices of the repeat form's "Repeat" (docs/design.md EVT-15), the usual calendars' list: weekly on
 * the event's weekday, daily, every weekday, monthly on its numbered weekday, on the last such weekday or
 * on its day of the month, annually, or a custom rule the form's other fields give. Each but custom is a
 * rule of its own, worked out from the event's first meeting ({@see RepeatStart}).
 */
enum RepeatPreset: string
{
    /** Every week on the event's weekday. */
    case Weekly = 'weekly';

    /** Every day. */
    case Daily = 'daily';

    /** Every week on Monday to Friday. */
    case Weekdays = 'weekdays';

    /** Every month on the event's numbered weekday, such as the second Tuesday. */
    case MonthlyWeekday = 'monthlyWeekday';

    /** Every month on the last such weekday as the event's. */
    case MonthlyLast = 'monthlyLast';

    /** Every month on the event's day of the month. */
    case MonthlyDay = 'monthlyDay';

    /** Every year on the event's day. */
    case Yearly = 'yearly';

    /** The rule the form's "Repeat every", "Repeat on" and monthly choice give. */
    case Custom = 'custom';

    /**
     * The choices that fit an event's first meeting, each with its words, in the order the list draws
     * them: every weekday only for an event on Monday to Friday; for a month, its numbered weekday where
     * it is the first to the fourth, else its day of the month, and the last such weekday where it is
     * that. Without a meeting only daily and custom fit.
     *
     * @param  ?RepeatStart  $start  The first meeting's day, or null for none.
     * @return array<string, string> The words by value.
     */
    public static function offered(?RepeatStart $start): array
    {
        $cases = $start === null ? [self::Daily, self::Custom] : array_values(array_filter([
            self::Weekly,
            self::Daily,
            in_array($start->weekday, EventWords::WORKDAYS, true) ? self::Weekdays : null,
            $start->numberedWeekday() !== null ? self::MonthlyWeekday : self::MonthlyDay,
            $start->lastWeekday() !== null ? self::MonthlyLast : null,
            self::Yearly,
            self::Custom,
        ]));
        $offered = [];
        foreach ($cases as $case) {
            $offered[$case->value] = $case === self::Custom
                ? 'Custom…'
                : EventWords::repeats(new RepeatEventRequestRecurrence($case->frequency(), byDay: $case->byDay($start), byMonthDay: $case->byMonthDay($start)), $start?->local);
        }

        return $offered;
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
     * The weekdays the choice sends, as the standard writes them: the event's weekday, Monday to Friday,
     * or its numbered or last weekday; left out for the others.
     *
     * @param  ?RepeatStart  $start  The first meeting's day; null leaves out what it would give.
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
            $this === self::Weekdays => EventWords::WORKDAYS,
            $day !== null => [$day],
            default => Omitted::Field,
        };
    }

    /**
     * The day of the month the choice sends, the event's own for monthly on its day; left out for the
     * others.
     *
     * @param  ?RepeatStart  $start  The first meeting's day; null leaves it out.
     * @return list<int>|Omitted
     */
    public function byMonthDay(?RepeatStart $start): array|Omitted
    {
        return $this === self::MonthlyDay && $start !== null ? [$start->day] : Omitted::Field;
    }
}
