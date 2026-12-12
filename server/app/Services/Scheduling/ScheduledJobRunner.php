<?php

declare(strict_types=1);

namespace App\Services\Scheduling;

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\CredentialType;
use App\Enums\LogContextKey;
use App\Enums\Scheduling\Schedule;
use App\Models\Scheduling\ScheduledJob;
use App\Services\Audit\AuditedConnection;
use App\Support\Audit\Actor;
use App\Support\Audit\RecordGone;
use App\Support\Database\DatabaseFailure;
use App\Support\Refusal;
use App\Support\Scheduling\SchedulableJobs;
use App\Support\System\AlertHandler;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Log\Context\Repository;
use Psr\Log\LoggerInterface;

/**
 * Runs one row of `scheduled_jobs` now, in this process: what the scheduler's event for the row runs
 * (docs/design.md OPS-12, D134, AUD-4).
 *
 * The row is read as it is now, and its job is made only through {@see SchedulableJobs}: a key that names
 * no schedulable job, or arguments that are not what the job declares, is refused and the run recorded
 * as failed, whatever the row says, so a row written around the service can never run anything else.
 * The run is the system's doing at the request of the person who scheduled the row: the actor is a job,
 * for that person, caused by the row, set for the whole run. Its run row is written here, with this
 * process's id.
 *
 * One process runs a row at a time: the run holds the session lock `scheduledJob:<id>` for its whole
 * length, which ends with its process however that ends, and a run that finds it taken is recorded as
 * skipped and does nothing. A one-off row is removed as its run starts, in a transaction of its own, so a
 * process that dies part way never leaves it to run again; its run row, and a migration's step records,
 * keep what happened. A one-off row a person removed before its run starts does not run.
 */
final readonly class ScheduledJobRunner
{
    /** The lock a row's run holds, before the row's public id. */
    public const string LOCK_PREFIX = 'scheduledJob:';

    /**
     * @param  ScheduledJobs  $jobs  The rows.
     * @param  SchedulableJobs  $schedulable  Makes a row's job.
     * @param  SchedulerRuns  $runs  The run rows.
     * @param  ActorContext  $actors  Who is acting.
     * @param  Dispatcher  $bus  Runs the job's `handle()` with its collaborators.
     * @param  ConnectionResolverInterface  $connections  The transaction a one-off row is removed in. Its default connection is asked at each call.
     * @param  Repository  $context  Laravel's Context: the run's request id, and the job being worked.
     * @param  LoggerInterface  $log  The log.
     * @param  NamedLock  $locks  The row's lock.
     */
    public function __construct(
        private ScheduledJobs $jobs,
        private SchedulableJobs $schedulable,
        private SchedulerRuns $runs,
        private ActorContext $actors,
        private Dispatcher $bus,
        private ConnectionResolverInterface $connections,
        private Repository $context,
        private LoggerInterface $log,
        private NamedLock $locks,
    ) {}

    /**
     * Run a row, unless another process is running it.
     *
     * @param  string  $publicId  The row's public id.
     * @return bool Whether the job ran and succeeded, or was skipped because it is running already.
     */
    public function run(string $publicId): bool
    {
        $lock = self::LOCK_PREFIX.$publicId;
        if (! $this->locks->acquireForSession($lock, 0)) {
            $row = $this->jobs->find($publicId);
            if ($row !== null && $row->schedule !== Schedule::Once) {
                $this->runs->skipped($row->job, $publicId);
            }
            $this->log->info('A scheduled job was due while another process runs it; it was skipped', ['scheduledJobId' => $publicId]);

            return true;
        }
        $held = fn (): bool => $this->runHeld($publicId);
        try {
            return $this->connections->connection() instanceof AuditedConnection ? $this->connections->connection()->withoutReconnecting($held) : $held();
        } finally {
            $this->release($lock);
        }
    }

    /**
     * Run a row, holding its lock.
     *
     * @param  string  $publicId  The row's public id.
     * @return bool Whether the job ran and succeeded.
     */
    private function runHeld(string $publicId): bool
    {
        $row = $this->jobs->find($publicId);
        if ($row === null) {
            $this->log->warning('A scheduled job was due and its row is gone', ['scheduledJobId' => $publicId]);

            return false;
        }
        $this->context->add(LogContextKey::Job->value, 'scheduledJob:'.$publicId);
        $requestId = $this->context->get(LogContextKey::RequestId->value);
        $actor = self::actorFor($row, is_string($requestId) ? $requestId : null);
        if (! $this->removeOnce($row, $actor)) {
            return false;
        }
        $job = $this->schedulable->make($row->job, $row->parameters);
        $runId = $this->runs->start($row->job, $publicId);
        if ($job instanceof Refusal) {
            $this->runs->finish($runId, 'Refused: '.$job->message.' '.implode(' ', array_map(
                static fn (string $field, string $fault): string => "{$field}: {$fault}",
                array_keys($job->fields),
                $job->fields,
            )));
            $this->log->error('A scheduled job was refused: its row names no schedulable job, or arguments it does not declare', ['scheduledJobId' => $publicId, 'job' => $row->job]);

            return false;
        }

        $error = null;
        try {
            $this->actors->actingAs($actor, fn (): mixed => $this->bus->dispatchNow($job));
        } catch (\Throwable $failure) {
            $error = DatabaseFailure::describe($failure);
            $this->log->error('A scheduled job failed', ['scheduledJobId' => $publicId, 'job' => $row->job, AlertHandler::ABOUT => 'job '.$row->job, 'error' => $error]);
        }
        $this->runs->finish($runId, $error);

        return $error === null;
    }

    /**
     * The actor of a row's run: the system, for the person who scheduled it.
     *
     * @param  ScheduledJob  $row  The row.
     * @param  ?string  $requestId  The request id the run was given.
     */
    public static function actorFor(ScheduledJob $row, ?string $requestId): Actor
    {
        return new Actor(
            origin: ActorOrigin::Job,
            type: ActorType::System,
            credentialType: CredentialType::None,
            requestId: $requestId,
            forPersonId: $row->scheduled_by_person,
            cause: 'scheduledJob:'.$row->public_id,
        );
    }

    /**
     * Remove a one-off row as its run starts, as the system acting for the row's person.
     *
     * @param  ScheduledJob  $row  The row.
     * @param  Actor  $actor  The run's actor.
     * @return bool Whether the run goes on: false when a person removed the one-off row first.
     */
    private function removeOnce(ScheduledJob $row, Actor $actor): bool
    {
        if ($row->schedule !== Schedule::Once) {
            return true;
        }
        try {
            $this->actors->actingAs($actor, fn (): bool => $this->connections->connection()->transaction(function () use ($row): bool {
                $this->jobs->remove($row);

                return true;
            }));
        } catch (RecordGone) {
            $this->log->info('A one-off scheduled job was removed before its run started; it did not run', ['scheduledJobId' => $row->public_id]);

            return false;
        }

        return true;
    }

    /**
     * Release a row's lock. When the session that held it was lost, the lock went with it, so a failure
     * here is not the run's.
     *
     * @param  string  $lock  The lock's name.
     */
    private function release(string $lock): void
    {
        try {
            $this->locks->releaseForSession($lock);
        } catch (\Throwable $failure) {
            $this->log->warning('The lock of a scheduled job\'s run could not be released; its session is gone', ['lock' => $lock, 'error' => DatabaseFailure::describe($failure)]);
        }
    }
}
