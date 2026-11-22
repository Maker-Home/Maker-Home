<?php

declare(strict_types=1);

namespace App\Support\Admin\Events;

use App\ApiClient\RecurrenceFrequency;
use App\ApiClient\RepeatEventRequestRecurrence;

/**
 * The three choices of the repeat form (docs/design.md EVT-15), each sent to the server as a recurrence in
 * the calendar standard's terms: every so many weeks is weekly every so many weeks, and each month on the
 * same or the last weekday is monthly on the first meeting's numbered weekday or on its last such weekday.
 */
enum RepeatChoice: string
{
    /** Every so many weeks, on the first meeting's weekday. */
    case EveryWeeks = 'everyWeeks';

    /** Each month on the same numbered weekday as the first meeting, such as the second Saturday. */
    case MonthlySameWeekday = 'monthlySameWeekday';

    /** Each month on the last such weekday. */
    case MonthlyLastWeekday = 'monthlyLastWeekday';

    /**
     * The choice a recurrence the form built was made from.
     *
     * @param  RepeatEventRequestRecurrence  $recurrence  The recurrence, as the form built it.
     */
    public static function of(RepeatEventRequestRecurrence $recurrence): self
    {
        if ($recurrence->frequency === RecurrenceFrequency::Weekly) {
            return self::EveryWeeks;
        }

        return is_array($recurrence->byDay) && str_starts_with($recurrence->byDay[0] ?? '', '-1') ? self::MonthlyLastWeekday : self::MonthlySameWeekday;
    }
}
