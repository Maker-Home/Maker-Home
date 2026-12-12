<?php

declare(strict_types=1);

namespace App\Services\System;

use App\Contracts\SettingsReader;
use App\Enums\System\HealthStatus;
use App\Services\JobQueue\JobQueueItems;
use App\Services\Scheduling\SchedulerRuns;
use App\Support\Api\ExceptionResponses;
use App\Support\System\HealthWatch;
use App\Support\System\SystemSettings;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Whether the server can do its work, for the health address (docs/design.md OPS-4, OPS-10): its database
 * answers, its scheduler is ticking, and work waiting on the job queue is being taken by a worker.
 *
 * Every watch the system keeps runs inside the scheduler, so a stopped scheduler is seen only from
 * outside: the health address says failing once the scheduler has started no run for longer than a
 * setting allows (a job runs every minute), and once a job has been due on a queue for longer than
 * another setting allows with no worker taking it. A queue whose worker has claimed one of its jobs
 * within the time a claim lasts is behind, not stopped, so work queued behind a long job is no failure.
 * A queue with nothing waiting says nothing of the workers, since an idle worker leaves no trace and
 * none is needed. A scheduler that has never run, on a
 * fresh install or a stage that runs none, says nothing either: what is watched is one that has stopped.
 *
 * What failed is not said in the answer: the address is public. The log says it, at warning, each time it
 * is asked; a fault of the check itself, which is no answer about the server, is logged at error with the
 * exception's class and message, and the address still says failing. A database that does not answer fails the request before it reaches here, in the API layer's
 * own steps; that request is answered failing where the layer's failures are answered
 * ({@see ExceptionResponses}), so the address says failing itself either way.
 */
final readonly class Health
{
    /** The health address, as a request's path is matched before the API layer has found its route. */
    public const string ADDRESS = 'api/v1/health';

    /**
     * @param  ConnectionResolverInterface  $connections  The database.
     * @param  SettingsReader  $settings  How long the scheduler may be quiet and a job may wait.
     * @param  SchedulerRuns  $runs  When the scheduler last started a run.
     * @param  JobQueueItems  $queue  Since when a job has waited.
     * @param  ClockInterface  $clock  The time now.
     * @param  LoggerInterface  $log  Where what failed is said.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private SettingsReader $settings,
        private SchedulerRuns $runs,
        private JobQueueItems $queue,
        private ClockInterface $clock,
        private LoggerInterface $log,
    ) {}

    /**
     * The server's health now.
     */
    public function status(): HealthStatus
    {
        try {
            $this->connections->connection()->select('SELECT 1');
        } catch (\Throwable) {
            $this->log->warning('The health address answers failing', ['reasons' => ['The database does not answer.']]);

            return HealthStatus::Failing;
        }
        try {
            $failures = $this->failures(CarbonImmutable::instance($this->clock->now()));
        } catch (\Throwable $fault) {
            $this->log->error('The health address could not tell whether the server can do its work', ['exception' => $fault::class, 'reason' => $fault->getMessage()]);

            return HealthStatus::Failing;
        }
        if ($failures === []) {
            return HealthStatus::Ok;
        }
        $this->log->warning('The health address answers failing', ['reasons' => $failures]);

        return HealthStatus::Failing;
    }

    /**
     * What the address watches at a moment: the scheduler's last run and whether it has stopped, and the
     * jobs no worker has taken, the one due longest and whether the queue is stuck. The address and the system's
     * status both read it, so the two never disagree.
     *
     * @param  CarbonImmutable  $now  The time now.
     */
    public function watch(CarbonImmutable $now): HealthWatch
    {
        $ticked = $this->runs->lastStartedAt();
        $untaken = $this->queue->untaken($now);
        $waiting = $untaken->oldestSince;

        return new HealthWatch(
            $ticked,
            $ticked !== null && $ticked->lessThan($now->subSeconds($this->settings->integer(SystemSettings::HEALTH_SCHEDULER_QUIET_SECONDS))),
            $untaken->count,
            $waiting,
            $waiting !== null && $waiting->lessThan($now->subSeconds($this->settings->integer(SystemSettings::HEALTH_WORKER_WAIT_SECONDS))),
        );
    }

    /**
     * What keeps the server from its work, in words for the log; none when nothing does.
     *
     * @param  CarbonImmutable  $now  The time now.
     * @return list<string>
     */
    private function failures(CarbonImmutable $now): array
    {
        $watch = $this->watch($now);
        $failures = [];
        if ($watch->schedulerStopped && $watch->lastRunStartedAt !== null) {
            $failures[] = 'The scheduler has started no run since '.$watch->lastRunStartedAt->utc()->toIso8601ZuluString().', past the '
                .$this->settings->integer(SystemSettings::HEALTH_SCHEDULER_QUIET_SECONDS).' seconds allowed.';
        }
        if ($watch->queueStuck && $watch->oldestWaitingSince !== null) {
            $failures[] = 'A job has been due on the job queue since '.$watch->oldestWaitingSince->utc()->toIso8601ZuluString().' and no worker has taken it, past the '
                .$this->settings->integer(SystemSettings::HEALTH_WORKER_WAIT_SECONDS).' seconds allowed.';
        }

        return $failures;
    }
}
