<?php

declare(strict_types=1);

namespace App\Services\Scheduling;

use App\Enums\Scheduling\ScheduledJobRunState;
use App\Enums\Scheduling\SchedulerRunStatus;
use App\Enums\WorkingTable;
use App\Services\Audit\WorkingStore;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\PublicIdGenerator;
use App\Support\Refusal;
use App\Support\Scheduling\ProcessDetails;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * The scheduler's row for every run, `scheduler_runs` (docs/design.md OPS-12, D163): the one place they
 * are written, read and purged.
 *
 * A run starts as `running` with this process's host and id and ends as `succeeded` or `failed`, with the
 * error when it failed; a run that could not start because its run before was still going is one row,
 * `skipped`. A row left `running` by a process that died is ended as `failed` by the watch on stuck runs
 * once it is past its limit ({@see StuckSchedulerRuns}). An error is kept as its writer described it, so no row value reaches it.
 *
 * Every run's start is also a log line at debug and its end one at info with its state, so the log
 * shows every scheduled job as it shows every request (LOG-1); a failure's error is in the row, and its
 * runner logs it.
 */
final readonly class SchedulerRuns
{
    /** How long a row is kept: a week. */
    public const int KEEP_DAYS = 7;

    /** PostgreSQL's code for a table that does not exist. */
    private const string UNDEFINED_TABLE = '42P01';

    /** How long an error is kept, in characters. */
    private const int ERROR_LENGTH = 2000;

    /** The format a moment is written in. */
    private const string MOMENT_FORMAT = 'Y-m-d H:i:s.uP';

    /**
     * @param  WorkingStore  $store  Writes the table.
     * @param  PublicIdGenerator  $ids  Makes each run's id.
     * @param  ClockInterface  $clock  The time now.
     * @param  ProcessDetails  $process  This process's host and id.
     * @param  CursorPager  $pager  Pages the list.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private WorkingStore $store,
        private PublicIdGenerator $ids,
        private ClockInterface $clock,
        private ProcessDetails $process,
        private CursorPager $pager,
        private LoggerInterface $log,
    ) {}

    /**
     * Record that a run starts now.
     *
     * @param  string  $job  The job's key.
     * @param  ?string  $scheduledJobId  The public id of the row it runs for, when a person scheduled it.
     * @return int The row's key, for {@see finish()}.
     */
    public function start(string $job, ?string $scheduledJobId = null): int
    {
        $this->log->debug('Scheduled job started', ['job' => $job, 'scheduledJobId' => $scheduledJobId]);

        return $this->whilePending(0, fn (): int => $this->store->write(WorkingTable::SchedulerRuns, fn (Builder $table): int => $table->insertGetId([
            ...$this->newRow($job, $scheduledJobId, SchedulerRunStatus::Running),
            'ended_at' => null,
        ])));
    }

    /**
     * Record that a run has ended, when it is still recorded as running.
     *
     * @param  int  $runId  The row's key.
     * @param  ?string  $error  Its error, as described for the record; null when it succeeded.
     * @return bool Whether the row was still running and is now ended.
     */
    public function finish(int $runId, ?string $error): bool
    {
        $state = $error === null ? SchedulerRunStatus::Succeeded : SchedulerRunStatus::Failed;
        if ($runId === 0) {
            $this->log->info('Scheduled job ended', ['state' => $state->value]);

            return false;
        }
        $job = $this->store->table(WorkingTable::SchedulerRuns)->where('id', $runId)->value('job');
        $this->log->info('Scheduled job ended', ['job' => is_string($job) ? $job : null, 'state' => $state->value]);

        return $this->store->write(WorkingTable::SchedulerRuns, fn (Builder $table): int => $table
            ->where('id', $runId)->where('state', SchedulerRunStatus::Running->value)
            ->update([
                'state' => $state->value,
                'ended_at' => $this->now(),
                'error' => $error === null ? null : mb_substr($error, 0, self::ERROR_LENGTH),
            ])) === 1;
    }

    /**
     * Record that a run started now was skipped instead, its row ended at once.
     *
     * @param  int  $runId  The row's key, still running.
     */
    public function markSkipped(int $runId): void
    {
        if ($runId === 0) {
            return;
        }
        $this->store->write(WorkingTable::SchedulerRuns, fn (Builder $table): int => $table
            ->where('id', $runId)->where('state', SchedulerRunStatus::Running->value)
            ->update(['state' => SchedulerRunStatus::Skipped->value, 'ended_at' => $this->now(), 'error' => self::skippedError()]));
    }

    /**
     * Record a run that did not start because its run before was still going.
     *
     * @param  string  $job  The job's key.
     * @param  ?string  $scheduledJobId  The public id of the row, when a person scheduled it.
     */
    public function skipped(string $job, ?string $scheduledJobId = null): void
    {
        $this->whilePending(false, fn (): bool => $this->store->write(WorkingTable::SchedulerRuns, fn (Builder $table): bool => $table->insert([
            ...$this->newRow($job, $scheduledJobId, SchedulerRunStatus::Skipped),
            'ended_at' => $this->now(),
            'error' => self::skippedError(),
        ])));
    }

    /**
     * End the newest run of a job that started in the background on this host and is still recorded as
     * running: the scheduler's own process records the start, and the process that finishes the
     * background run records the end.
     *
     * @param  string  $job  The job's key.
     * @param  ?string  $error  Its error; null when it succeeded.
     */
    public function finishInBackground(string $job, ?string $error): void
    {
        $runId = $this->whilePending(null, fn (): mixed => $this->store->table(WorkingTable::SchedulerRuns)
            ->where('job', $job)->where('host', $this->process->host)->where('state', SchedulerRunStatus::Running->value)
            ->orderByDesc('id')->value('id'));
        if (is_int($runId)) {
            $this->finish($runId, $error);
        }
    }

    /**
     * Remove the rows of runs that started more than a week ago.
     *
     * @return int How many were removed.
     */
    public function purge(): int
    {
        $before = CarbonImmutable::instance($this->clock->now())->utc()->subDays(self::KEEP_DAYS)->format(self::MOMENT_FORMAT);

        return $this->store->write(WorkingTable::SchedulerRuns, static fn (Builder $table): int => $table->where('started_at', '<', $before)->delete());
    }

    /**
     * One page of the runs, the newest first.
     *
     * @param  ?string  $job  Only runs of the job with this key.
     * @param  ?string  $scheduledJobId  Only runs of this job a person scheduled.
     * @param  ?ScheduledJobRunState  $state  Only runs with this state, as the API names it.
     * @param  PageRequest  $page  The page asked for.
     * @return Page<\stdClass>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(?string $job, ?string $scheduledJobId, ?ScheduledJobRunState $state, PageRequest $page): Page|Refusal
    {
        $query = $this->store->table(WorkingTable::SchedulerRuns)->orderByDesc('id');
        if ($job !== null) {
            $query->where('job', $job);
        }
        if ($scheduledJobId !== null) {
            $query->where('scheduled_job_id', $scheduledJobId);
        }
        if ($state !== null) {
            $query->whereIn('state', array_map(static fn (SchedulerRunStatus $stored): string => $stored->value, $state->stored()));
        }

        /** @var Page<\stdClass>|Refusal */
        return $this->pager->page($query, $page);
    }

    /**
     * The runs recorded as running now, oldest first; none while the table's migration is pending.
     *
     * @return list<array{id: int, job: string, scheduledJobId: ?string, startedAt: CarbonImmutable}>
     */
    public function running(): array
    {
        /** @var list<object{id: int|string, job: string, scheduled_job_id: ?string, started_at: string}> $rows */
        $rows = $this->whilePending([], fn (): array => $this->store->table(WorkingTable::SchedulerRuns)
            ->where('state', SchedulerRunStatus::Running->value)->orderBy('started_at')->orderBy('id')
            ->get(['id', 'job', 'scheduled_job_id', 'started_at'])->all());

        return array_map(static fn (object $row): array => [
            'id' => (int) $row->id,
            'job' => (string) $row->job,
            'scheduledJobId' => $row->scheduled_job_id === null ? null : (string) $row->scheduled_job_id,
            'startedAt' => CarbonImmutable::parse((string) $row->started_at),
        ], $rows);
    }

    /**
     * When the scheduler last started a run of any job, whatever became of it (OPS-4): the newest sign
     * that it is ticking. Null when it has started none, or while the table's migration is pending.
     */
    public function lastStartedAt(): ?CarbonImmutable
    {
        $newest = $this->whilePending(null, fn (): mixed => $this->store->table(WorkingTable::SchedulerRuns)->max('started_at'));

        return $newest === null ? null : CarbonImmutable::parse((string) $newest);
    }

    /**
     * How many runs that started at or after a moment failed, in one statement; none while the table's
     * migration is pending.
     *
     * @param  CarbonImmutable  $since  The moment.
     */
    public function failedSince(CarbonImmutable $since): int
    {
        $from = $since->utc()->format(self::MOMENT_FORMAT);

        return $this->whilePending(0, fn (): int => $this->store->table(WorkingTable::SchedulerRuns)
            ->where('state', SchedulerRunStatus::Failed->value)->where('started_at', '>=', $from)->count());
    }

    /**
     * When each of some jobs last started a run, and last started one that succeeded.
     *
     * @param  'job'|'scheduled_job_id'  $column  What names the jobs: their keys, or the rows' public ids.
     * @param  list<string>  $names  The jobs.
     * @return array<string, array{lastRunAt: ?CarbonImmutable, lastSuccessAt: ?CarbonImmutable}> By name.
     */
    public function lastRuns(string $column, array $names): array
    {
        $answer = [];
        foreach ($names as $name) {
            $answer[$name] = ['lastRunAt' => null, 'lastSuccessAt' => null];
        }
        if ($names === []) {
            return $answer;
        }
        $rows = $this->store->table(WorkingTable::SchedulerRuns)
            ->whereIn($column, $names)
            ->whereIn('state', [SchedulerRunStatus::Running->value, SchedulerRunStatus::Succeeded->value, SchedulerRunStatus::Failed->value])
            ->groupBy($column)
            ->selectRaw("{$column} AS name, max(started_at) AS last_run_at, max(started_at) FILTER (WHERE state = ?) AS last_success_at", [SchedulerRunStatus::Succeeded->value])
            ->get();
        foreach ($rows as $row) {
            $answer[(string) $row->name] = [
                'lastRunAt' => $row->last_run_at === null ? null : CarbonImmutable::parse((string) $row->last_run_at),
                'lastSuccessAt' => $row->last_success_at === null ? null : CarbonImmutable::parse((string) $row->last_success_at),
            ];
        }

        return $answer;
    }

    /**
     * Write a run row, or, while the table's migration is pending, write nothing and answer the default,
     * so the scheduler still runs its jobs on a host that has not upgraded. Row 0 is no row, which
     * {@see finish()} and {@see markSkipped()} then find nothing of.
     *
     * @template TResult
     *
     * @param  TResult  $pending  What is answered while the table is missing.
     * @param  \Closure(): TResult  $write  The write.
     * @return TResult
     *
     * @throws QueryException Any other failure.
     */
    private function whilePending(mixed $pending, \Closure $write): mixed
    {
        try {
            return $write();
        } catch (QueryException $exception) {
            if ($exception->getCode() === self::UNDEFINED_TABLE) {
                return $pending;
            }

            throw $exception;
        }
    }

    /**
     * The columns of a new row.
     *
     * @param  string  $job  The job's key.
     * @param  ?string  $scheduledJobId  The row it runs for.
     * @param  SchedulerRunStatus  $state  Its state.
     * @return array<string, string|int|null>
     */
    private function newRow(string $job, ?string $scheduledJobId, SchedulerRunStatus $state): array
    {
        return [
            'public_id' => $this->ids->next()->value,
            'job' => mb_substr($job, 0, 200),
            'scheduled_job_id' => $scheduledJobId,
            'state' => $state->value,
            'host' => $this->process->host,
            'process_id' => $this->process->processId,
            'started_at' => $this->now(),
        ];
    }

    /**
     * What a skipped run's row says.
     */
    private static function skippedError(): string
    {
        return 'Skipped: the run before was still going when this one was due.';
    }

    /**
     * The time now, as a moment is written.
     */
    private function now(): string
    {
        return CarbonImmutable::instance($this->clock->now())->utc()->format(self::MOMENT_FORMAT);
    }
}
