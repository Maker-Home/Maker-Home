<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Jobs;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Jobs\SchedulableJob;
use App\Http\Resources\Jobs\SchedulableJobList;
use App\Support\Api\SectionPager;
use App\Support\Refusal;
use App\Support\Scheduling\SchedulableJobs;

/**
 * List the jobs that can be scheduled (docs/design.md OPS-12, D134): only those that declare themselves
 * schedulable, with the parameters each declares, by key.
 */
final readonly class ListSchedulableJobs
{
    /**
     * @param  SchedulableJobs  $jobs  The schedulable jobs.
     * @param  SectionPager  $pager  Pages the list.
     */
    public function __construct(
        private SchedulableJobs $jobs,
        private SectionPager $pager,
    ) {}

    /**
     * One page of them.
     *
     * @param  PagedListRequest  $request  The page.
     * @return SchedulableJobList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request): SchedulableJobList|Refusal
    {
        $page = $this->pager->page([array_map(SchedulableJob::of(...), $this->jobs->all())], $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }
        /** @var list<SchedulableJob> $items */
        $items = $page->items;

        return new SchedulableJobList($items, $page->nextCursor, $page->previousCursor, $page->totalSize, $page->totalSizeIsMore);
    }
}
