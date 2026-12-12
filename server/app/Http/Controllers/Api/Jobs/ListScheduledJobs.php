<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Jobs;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Jobs\ScheduledJobList;
use App\Services\Scheduling\BuiltInSchedule;
use App\Services\Scheduling\ScheduledJobResources;
use App\Services\Scheduling\ScheduledJobs;
use App\Support\Api\SectionPager;
use App\Support\Refusal;

/**
 * List the scheduled jobs (docs/design.md OPS-12, OPS-4): every built-in job by key, with when it runs as
 * it is declared, then the jobs people scheduled in the order they were made, each with when its last run
 * and its last success started.
 */
final readonly class ListScheduledJobs
{
    /**
     * @param  BuiltInSchedule  $builtIn  The built-in jobs.
     * @param  ScheduledJobs  $rows  The rows.
     * @param  SectionPager  $pager  Pages the two as one list.
     * @param  ScheduledJobResources  $resources  Each job's row.
     */
    public function __construct(
        private BuiltInSchedule $builtIn,
        private ScheduledJobs $rows,
        private SectionPager $pager,
        private ScheduledJobResources $resources,
    ) {}

    /**
     * One page of them.
     *
     * @param  PagedListRequest  $request  The page.
     * @return ScheduledJobList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request): ScheduledJobList|Refusal
    {
        $builtIn = [];
        foreach ($this->builtIn->jobs() as $key => $timing) {
            $builtIn[] = [$key, $timing];
        }
        $page = $this->pager->page([$builtIn, $this->rows->listed()], $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new ScheduledJobList($this->resources->rows($page->items), $page->nextCursor, $page->previousCursor, $page->totalSize, $page->totalSizeIsMore);
    }
}
