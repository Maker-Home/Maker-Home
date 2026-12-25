<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Reports;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Reports\ReportSchedule;
use App\Http\Resources\Reports\ReportScheduleList;
use App\Services\Reports\ReportSchedules;
use App\Support\Refusal;

/**
 * List the reports sent on a schedule (REP-5), the oldest first.
 *
 * Each says what it sends, how often and to whom, and whether it has outlived its maker, worked out at
 * each read: such a schedule sends nothing.
 */
final readonly class ListReportSchedules
{
    /**
     * @param  ReportSchedules  $schedules  The schedules.
     */
    public function __construct(private ReportSchedules $schedules) {}

    /**
     * One page of them.
     *
     * @return ReportScheduleList|Refusal `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request): ReportScheduleList|Refusal
    {
        $page = $this->schedules->page($request->page());
        if ($page instanceof Refusal) {
            return $page;
        }
        $names = $this->schedules->namesOfEach($page->items);
        $items = [];
        foreach ($page->items as $schedule) {
            $items[] = ReportSchedule::of($schedule, $names[$schedule->id]);
        }

        return new ReportScheduleList($items, $page->nextCursor, $page->previousCursor, $page->totalSize, $page->totalSizeIsMore);
    }
}
