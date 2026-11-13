<?php

declare(strict_types=1);

namespace App\Services\Scheduling;

use App\Enums\Catalogue\RefusalCode;
use App\Enums\Scheduling\Schedule;
use App\Models\Scheduling\ScheduledJob;
use App\Support\PublicId;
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
     */
    public function __construct(private SchedulableJobs $jobs) {}

    /**
     * Schedule a job.
     *
     * @param  string  $job  The key of a schedulable job.
     * @param  Schedule  $schedule  When it runs.
     * @param  ?\DateTimeImmutable  $runAt  When a one-off job runs; null for any other schedule.
     * @param  array<array-key, mixed>  $parameters  Its arguments, by parameter name.
     * @param  ?PublicId  $scheduledBy  The person scheduling it; null when the system schedules it for itself.
     * @return ScheduledJob|Refusal A refusal with code `notSchedulable` for a job or arguments the job does
     *                              not declare, or `malformed` for a time given or missing against the
     *                              schedule.
     */
    public function schedule(string $job, Schedule $schedule, ?\DateTimeImmutable $runAt, array $parameters, ?PublicId $scheduledBy): ScheduledJob|Refusal
    {
        $made = $this->jobs->make($job, $parameters);
        if ($made instanceof Refusal) {
            return $made;
        }
        if (($schedule === Schedule::Once) !== ($runAt !== null)) {
            return new Refusal(
                RefusalCode::Malformed,
                'A job that runs once needs its time, and only such a job has one.',
                'runAt is given where schedule is once, and only there.',
                ['runAt' => $schedule === Schedule::Once ? 'A job that runs once needs its time.' : 'Only a job that runs once has a time.'],
            );
        }
        $row = new ScheduledJob([
            'job' => $job,
            'schedule' => $schedule,
            'run_at' => $runAt,
            'parameters' => $parameters,
            'scheduled_by_person' => $scheduledBy?->value,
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
