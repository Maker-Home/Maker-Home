<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Jobs;

use App\Http\Requests\Jobs\ScheduleJobRequest;
use App\Http\Resources\Jobs\ScheduledJob;
use App\Http\Resources\Reference;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\Scheduling\ScheduledJobs;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Schedule a job (docs/design.md OPS-12, AUD-4, SEC-59): a schedulable job, with the parameters it
 * declares, on one of the eight schedules or once at a time. Its runs are the system's doing at this
 * person's request.
 *
 * An integration key given the permission schedules a job too, and the row records the key; its runs
 * are then the system's doing for nobody, with the job as their cause (API-22). Until the migration that
 * keeps the key has run, a key is refused as unavailable.
 */
final readonly class ScheduleJob
{
    /**
     * @param  ScheduledJobs  $jobs  The rows.
     * @param  ActedByCaller  $actors  Who schedules it: the caller's person, or an integration key.
     * @param  KeyColumns  $keyColumns  Whether a row keeps the key yet.
     */
    public function __construct(
        private ScheduledJobs $jobs,
        private ActedByCaller $actors,
        private KeyColumns $keyColumns,
    ) {}

    /**
     * Schedule it.
     *
     * @param  ScheduleJobRequest  $request  The job, its schedule, its time and its parameters.
     * @return ScheduledJob|Refusal A refusal with code `notSchedulable` for a job that does not declare
     *                              itself schedulable or parameters it does not declare, or `invalidArgument`
     *                              for a time given or missing against the schedule, or `unavailable`
     *                              for a key while the update that keeps it has not run.
     */
    public function __invoke(ScheduleJobRequest $request): ScheduledJob|Refusal
    {
        $by = $this->actors->of(Caller::of($request));
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $pending = $this->keyColumns->refusal($by, 'schedule jobs', ['scheduled_jobs.scheduled_by_integration_key_id']);
        if ($pending !== null) {
            return $pending;
        }
        $row = $this->jobs->schedule($request->job(), $request->schedule(), $request->runAt(), $request->parameters(), $by);

        return $row instanceof Refusal ? $row : ScheduledJob::ofRow($row, scheduledByKey: Reference::ofAny($by->key));
    }
}
