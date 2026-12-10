<?php

declare(strict_types=1);

namespace App\Enums\Scheduling;

/**
 * How often a built-in job runs, as it is declared in code, by the scheduler's own words (docs/design.md
 * OPS-12).
 */
enum ScheduleFrequency: string
{
    /** Every minute. */
    case EveryMinute = 'everyMinute';

    /** When the minute divides by five. */
    case EveryFiveMinutes = 'everyFiveMinutes';

    /** When the minute divides by ten. */
    case EveryTenMinutes = 'everyTenMinutes';

    /** At minute 00 of every hour. */
    case Hourly = 'hourly';

    /** Once a day, at its time. */
    case Daily = 'daily';

    /** Once a week, on its day at its time. */
    case Weekly = 'weekly';
}
