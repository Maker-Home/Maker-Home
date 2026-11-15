<?php

declare(strict_types=1);

namespace App\Enums\Events;

/**
 * How an event is repeated (docs/design.md EVT-15), on the organization's calendar, each repeat at the same time of day.
 */
enum EventRepeatPattern: string
{
    /** Every one to eight weeks. */
    case EveryWeeks = 'everyWeeks';

    /** Each month on the same numbered weekday, such as the second Saturday. A fifth weekday repeats only as the last. */
    case MonthlySameWeekday = 'monthlySameWeekday';

    /** Each month on the last such weekday. */
    case MonthlyLastWeekday = 'monthlyLastWeekday';
}
