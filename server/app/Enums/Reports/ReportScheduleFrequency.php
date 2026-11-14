<?php

declare(strict_types=1);

namespace App\Enums\Reports;

/**
 * How often a report is sent on a schedule (docs/design.md REP-5).
 */
enum ReportScheduleFrequency: string
{
    /** Every day, for the day before. */
    case Daily = 'daily';

    /** Once a week, on the weekday the schedule was made, for the day before. */
    case Weekly = 'weekly';

    /** Once a month, on the day of the month the schedule was made or the month's last day where it has fewer, for the day before. */
    case Monthly = 'monthly';
}
