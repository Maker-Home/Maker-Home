<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Reports;

use App\Models\Reports\ReportSchedule as ReportScheduleRecord;
use App\Services\Reports\ReportSchedules;

/**
 * Stop a report schedule (docs/design.md REP-5): it is removed, and sends nothing more.
 */
final readonly class RemoveReportSchedule
{
    /**
     * @param  ReportSchedules  $schedules  The schedules.
     */
    public function __construct(private ReportSchedules $schedules) {}

    /**
     * Remove it.
     *
     * @param  ReportScheduleRecord  $reportScheduleId  The schedule the path names.
     */
    public function __invoke(ReportScheduleRecord $reportScheduleId): null
    {
        $this->schedules->remove($reportScheduleId);

        return null;
    }
}
