<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Jobs;

use App\Http\Requests\Jobs\ScheduleJobRequest;
use App\Http\Resources\Jobs\ScheduledJob;
use App\Services\Scheduling\ScheduledJobs;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Schedule a job (docs/design.md OPS-12, AUD-4, SEC-59): a schedulable job, with the parameters it
 * declares, on one of the eight schedules or once at a time. Its runs are the system's doing at this
 * person's request.
 *
 * Who may schedule is the permission function's answer alone (PRM-11). The row names its person, so
 * `system.job.schedule` is for a person only (PRM-14) and the permission function refuses it to a key
 * alone; this controller decides nothing of its own about the credential.
 */
final readonly class ScheduleJob
{
    /**
     * @param  ScheduledJobs  $jobs  The rows.
     */
    public function __construct(private ScheduledJobs $jobs) {}

    /**
     * Schedule it.
     *
     * @param  ScheduleJobRequest  $request  The job, its schedule, its time and its parameters.
     * @return ScheduledJob|Refusal A refusal with code `notSchedulable` for a job that does not declare
     *                              itself schedulable or parameters it does not declare, or `malformed`
     *                              for a time given or missing against the schedule.
     *
     * @throws \LogicException When the permission function let a caller with no person through, which a
     *                         permission for a person only never does.
     */
    public function __invoke(ScheduleJobRequest $request): ScheduledJob|Refusal
    {
        $personId = Caller::of($request)->personId;
        if ($personId === null) {
            throw new \LogicException('system.job.schedule is for a person only: the permission step refuses it to a key alone.');
        }
        $row = $this->jobs->schedule($request->job(), $request->schedule(), $request->runAt(), $request->parameters(), $personId);

        return $row instanceof Refusal ? $row : ScheduledJob::ofRow($row);
    }
}
