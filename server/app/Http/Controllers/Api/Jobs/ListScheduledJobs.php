<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Jobs;

use App\Contracts\People\PersonRecords;
use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Jobs\ScheduledJob;
use App\Http\Resources\Jobs\ScheduledJobList;
use App\Http\Resources\Jobs\ScheduledJobTiming;
use App\Models\Scheduling\ScheduledJob as ScheduledJobRecord;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\Scheduling\BuiltInSchedule;
use App\Services\Scheduling\ScheduledJobs;
use App\Services\Scheduling\SchedulerRuns;
use App\Support\JobQueue\SectionPager;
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
     * @param  SchedulerRuns  $runs  The last runs.
     * @param  SectionPager  $pager  Pages the two as one list.
     * @param  PersonRecords  $people  The person kept for one who scheduled a job and was merged since.
     * @param  IntegrationKeyService  $keys  The integration key that scheduled a job, where a key did.
     */
    public function __construct(
        private BuiltInSchedule $builtIn,
        private ScheduledJobs $rows,
        private SchedulerRuns $runs,
        private SectionPager $pager,
        private PersonRecords $people,
        private IntegrationKeyService $keys,
    ) {}

    /**
     * One page of them.
     *
     * @param  PagedListRequest  $request  The page.
     * @return ScheduledJobList|Refusal A refusal with code `malformed` for a cursor this list did not give.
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
        $keys = [];
        $ids = [];
        foreach ($page->items as $item) {
            if ($item instanceof ScheduledJobRecord) {
                $ids[] = $item->public_id;
            } elseif (is_array($item)) {
                $keys[] = (string) $item[0];
            }
        }
        $keptFor = $this->people->keptFor(array_values(array_filter(array_map(
            static fn (mixed $item): ?string => $item instanceof ScheduledJobRecord ? $item->scheduled_by_person : null,
            $page->items,
        ), static fn (?string $id): bool => $id !== null)));
        $keyIds = $this->keys->publicIdsOf(array_map(static fn (mixed $item): ?int => $item instanceof ScheduledJobRecord ? $item->scheduled_by_integration_key_id : null, $page->items));
        $byKey = $this->runs->lastRuns('job', $keys);
        $byRow = $this->runs->lastRuns('scheduled_job_id', $ids);
        $items = [];
        foreach ($page->items as $item) {
            if ($item instanceof ScheduledJobRecord) {
                $last = $byRow[$item->public_id];
                $items[] = ScheduledJob::ofRow($item, $last['lastRunAt'], $last['lastSuccessAt'], $keptFor, $item->scheduled_by_integration_key_id === null ? null : ($keyIds[$item->scheduled_by_integration_key_id] ?? null));
            } elseif (is_array($item)) {
                $last = $byKey[(string) $item[0]];
                $items[] = ScheduledJob::builtIn((string) $item[0], $item[1] instanceof ScheduledJobTiming ? $item[1] : null, $last['lastRunAt'], $last['lastSuccessAt']);
            }
        }

        return new ScheduledJobList($items, $page->nextCursor);
    }
}
