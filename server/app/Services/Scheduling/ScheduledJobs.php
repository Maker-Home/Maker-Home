<?php

declare(strict_types=1);

namespace App\Services\Scheduling;

use App\Enums\Catalogue\RefusalCode;
use App\Enums\Scheduling\Schedule;
use App\Models\Scheduling\ScheduledJob;
use App\Services\IntegrationKeys\KeyColumns;
use App\Support\ActedBy;
use App\Support\Refusal;
use App\Support\Scheduling\SchedulableJobs;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;

/**
 * The jobs a person schedules, and those the system schedules for itself (docs/design.md OPS-12, D134):
 * the one place a row of `scheduled_jobs` is made, found, listed and removed.
 *
 * A row is made only for a job that declares itself schedulable, with arguments checked against what it
 * declares ({@see SchedulableJobs}); a one-off row needs its time, and no other row has one. Every write
 * is a record's, so its caller is inside a transaction with its actor set.
 */
final readonly class ScheduledJobs
{
    /** PostgreSQL's code for a table that does not exist. */
    private const string UNDEFINED_TABLE = '42P01';

    /**
     * @param  SchedulableJobs  $jobs  The schedulable jobs.
     * @param  KeyColumns  $keyColumns  Whether a row keeps the integration key that scheduled it yet.
     */
    public function __construct(
        private SchedulableJobs $jobs,
        private KeyColumns $keyColumns,
    ) {}

    /**
     * Schedule a job.
     *
     * @param  string  $job  The key of a schedulable job.
     * @param  Schedule  $schedule  When it runs.
     * @param  ?\DateTimeImmutable  $runAt  When a one-off job runs; null for any other schedule.
     * @param  array<array-key, mixed>  $parameters  Its arguments, by parameter name.
     * @param  ActedBy  $scheduledBy  Who schedules it: a person, an integration key, or the system for itself.
     * @return ScheduledJob|Refusal A refusal with code `notSchedulable` for a job or arguments the job does
     *                              not declare, or `invalidArgument` for a time given or missing against the
     *                              schedule.
     *
     * @throws \LogicException When a key schedules it before the column that keeps the key is there: the
     *                         operation's guard was not asked.
     */
    public function schedule(string $job, Schedule $schedule, ?\DateTimeImmutable $runAt, array $parameters, ActedBy $scheduledBy): ScheduledJob|Refusal
    {
        $made = $this->jobs->make($job, $parameters);
        if ($made instanceof Refusal) {
            return $made;
        }
        if (($schedule === Schedule::Once) !== ($runAt !== null)) {
            return new Refusal(
                RefusalCode::InvalidArgument,
                'A job that runs once needs its time, and only such a job has one.',
                'runAt is given where schedule is once, and only there.',
                ['runAt' => $schedule === Schedule::Once ? 'A job that runs once needs its time.' : 'Only a job that runs once has a time.'],
            );
        }
        $keyKept = $this->keyColumns->isThere('scheduled_jobs.scheduled_by_integration_key_id');
        if ($scheduledBy->isKey() && ! $keyKept) {
            throw new \LogicException('A key\'s act is refused until scheduled_jobs.scheduled_by_integration_key_id is there.');
        }
        $row = new ScheduledJob([
            'job' => $job,
            'schedule' => $schedule,
            'run_at' => $runAt,
            'parameters' => $parameters,
            'scheduled_by_person' => $scheduledBy->person?->public_id,
            ...($keyKept ? ['scheduled_by_integration_key_id' => $scheduledBy->key?->id] : []),
        ]);
        $row->save();

        return $row;
    }

    /**
     * A row by its public id.
     *
     * @param  string  $publicId  The id as a path or a command gave it.
     */
    public function find(string $publicId): ?ScheduledJob
    {
        return ScheduledJob::query()->where('public_id', $publicId)->first();
    }

    /**
     * Remove a row. The caller is inside a transaction, with its actor set.
     *
     * @param  ScheduledJob  $row  The row.
     */
    public function remove(ScheduledJob $row): void
    {
        $row->delete();
    }

    /**
     * Every row, oldest first: what each tick adds to the schedule. While the table's migration is
     * pending there are none, so the scheduler still runs the built-in jobs.
     *
     * @return Collection<int, ScheduledJob>
     */
    public function all(): Collection
    {
        try {
            return ScheduledJob::query()->orderBy('id')->get();
        } catch (QueryException $exception) {
            if ($exception->getCode() === self::UNDEFINED_TABLE) {
                return new Collection;
            }

            throw $exception;
        }
    }

    /**
     * The rows, oldest first, for a list.
     *
     * @return Builder<ScheduledJob>
     */
    public function listed(): Builder
    {
        return ScheduledJob::query()->orderBy('id');
    }
}
