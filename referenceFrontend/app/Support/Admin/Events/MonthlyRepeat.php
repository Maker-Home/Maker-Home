<?php

declare(strict_types=1);

namespace App\Support\Admin\Events;

/**
 * How a monthly repeat falls, the repeat form's choices for months (docs/design.md EVT-15): on the first
 * meeting's day of the month, on its numbered weekday, or on the last such weekday of the month.
 */
enum MonthlyRepeat: string
{
    /** On the first meeting's day of the month, such as day 15: sent as `byMonthDay`. */
    case Day = 'day';

    /** On the first meeting's numbered weekday, such as the second Tuesday: sent as `byDay`, `2TU`. */
    case Weekday = 'weekday';

    /** On the last such weekday of the month, such as the last Friday: sent as `byDay`, `-1FR`. */
    case Last = 'last';
}
