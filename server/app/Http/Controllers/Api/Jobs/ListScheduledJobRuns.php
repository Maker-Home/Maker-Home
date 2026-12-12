<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Jobs;

use App\Http\Requests\Jobs\ListScheduledJobRunsRequest;
use App\Http\Resources\Jobs\ScheduledJobRun;
use App\Http\Resources\Jobs\ScheduledJobRunList;
use App\Services\Scheduling\SchedulerRuns;
use App\Support\Refusal;

/**
 * List the runs of scheduled jobs (docs/design.md OPS-12): every run, with its state, process, host,
 * start and end, the newest first. Runs older than a week are purged.
 */
final readonly class ListScheduledJobRuns
{
    /**
     * @param  SchedulerRuns  $runs  The run rows.
     */
    public function __construct(private SchedulerRuns $runs) {}

    /**
     * One page of them.
     *
     * @param  ListScheduledJobRunsRequest  $request  The filters and the page.
     * @return ScheduledJobRunList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(ListScheduledJobRunsRequest $request): ScheduledJobRunList|Refusal
    {
        $page = $this->runs->page($request->job(), $request->scheduledJobId(), $request->state(), $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new ScheduledJobRunList(array_map(ScheduledJobRun::of(...), $page->items), $page->nextCursor, $page->previousCursor, $page->totalSize, $page->totalSizeIsMore);
    }
}
