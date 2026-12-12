<?php

declare(strict_types=1);

namespace App\Services\Scheduling;

use App\Contracts\People\PersonRepository;
use App\Http\Resources\Jobs\ScheduledJob;
use App\Http\Resources\Jobs\ScheduledJobTiming;
use App\Models\Scheduling\ScheduledJob as ScheduledJobRecord;
use App\Services\IntegrationKeys\IntegrationKeyService;

/**
 * The rows of the list of scheduled jobs (docs/design.md OPS-12, OPS-4, API-26): a built-in job by key, with
 * when it runs as it is declared, and a job a person scheduled from its row, each with when its last run and
 * its last success started. The list gives a page of them, and the check of a removal's `If-Match` builds
 * the row of one job a person scheduled again, the same way.
 */
final readonly class ScheduledJobResources
{
    /**
     * @param  SchedulerRuns  $runs  The last runs.
     * @param  PersonRepository  $people  The person kept for one who scheduled a job and was merged since.
     * @param  IntegrationKeyService  $keys  The integration key that scheduled a job, where a key did.
     */
    public function __construct(
        private SchedulerRuns $runs,
        private PersonRepository $people,
        private IntegrationKeyService $keys,
    ) {}

    /**
     * The rows of some jobs, in the order given.
     *
     * @param  list<mixed>  $items  Each a job a person scheduled, or a built-in job as its key and its timing.
     * @return list<ScheduledJob>
     */
    public function rows(array $items): array
    {
        $keys = [];
        $ids = [];
        foreach ($items as $item) {
            if ($item instanceof ScheduledJobRecord) {
                $ids[] = $item->public_id;
            } elseif (is_array($item)) {
                $keys[] = (string) $item[0];
            }
        }
        $keptFor = $this->people->resolveMergedIds(array_values(array_filter(array_map(
            static fn (mixed $item): ?string => $item instanceof ScheduledJobRecord ? $item->scheduled_by_person : null,
            $items,
        ), static fn (?string $id): bool => $id !== null)));
        $keyIds = $this->keys->referencesOf(array_map(static fn (mixed $item): ?int => $item instanceof ScheduledJobRecord ? $item->scheduled_by_integration_key_id : null, $items));
        $byKey = $this->runs->lastRuns('job', $keys);
        $byRow = $this->runs->lastRuns('scheduled_job_id', $ids);
        $rows = [];
        foreach ($items as $item) {
            if ($item instanceof ScheduledJobRecord) {
                $last = $byRow[$item->public_id];
                $rows[] = ScheduledJob::ofRow($item, $last['lastRunAt'], $last['lastSuccessAt'], $keptFor, $item->scheduled_by_integration_key_id === null ? null : ($keyIds[$item->scheduled_by_integration_key_id] ?? null));
            } elseif (is_array($item)) {
                $last = $byKey[(string) $item[0]];
                $rows[] = ScheduledJob::builtIn((string) $item[0], $item[1] instanceof ScheduledJobTiming ? $item[1] : null, $last['lastRunAt'], $last['lastSuccessAt']);
            }
        }

        return $rows;
    }

    /**
     * The row of one job a person scheduled.
     *
     * @param  ScheduledJobRecord  $job  The job.
     */
    public function one(ScheduledJobRecord $job): ScheduledJob
    {
        return $this->rows([$job])[0];
    }
}
