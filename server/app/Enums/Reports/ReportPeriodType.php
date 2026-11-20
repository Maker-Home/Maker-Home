<?php

declare(strict_types=1);

namespace App\Enums\Reports;

/**
 * What a report is run for (docs/design.md REP-2, REP-9): the state on one day, what happened over a
 * period of days, which can be set beside the period of the same length just before it, or the state as
 * it stands when the report is run.
 */
enum ReportPeriodType: string
{
    /** The state on one day, as it was at that day's end, or now for today: a list of members on a day. */
    case Day = 'day';

    /** What happened from one day to another, both counted: what was raised in a month. */
    case Period = 'period';

    /** The state as it stands when the report is run, which takes no day: who is certified for each tool. */
    case Now = 'now';
}
