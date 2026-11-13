<?php

declare(strict_types=1);

namespace App\Jobs\Scheduling;

use App\Contracts\Scheduling\SchedulableJob;
use App\Services\Scheduling\SchedulerRuns;
use App\Support\Scheduling\JobArguments;
use App\Support\Scheduling\JobParameter;
use Psr\Log\LoggerInterface;

/**
 * Removes the scheduler's rows of runs that started more than a week ago (docs/design.md OPS-12,
 * AUD-1). The scheduling part's service provider schedules it daily; it takes no parameters, so a person
 * may also schedule it. It is not a queued job: the scheduler runs it in the tick, so the run row the
 * tick writes is the purge's own, with its real end and its error.
 */
final readonly class PurgeSchedulerRuns implements SchedulableJob
{
    /**
     * The job's key.
     */
    #[\Override]
    public static function key(): string
    {
        return 'scheduling.purgeRuns';
    }

    /**
     * What it does.
     */
    #[\Override]
    public static function description(): string
    {
        return 'Removes the rows of scheduled job runs that started more than a week ago.';
    }

    /**
     * It takes none.
     *
     * @return list<JobParameter>
     */
    #[\Override]
    public static function parameters(): array
    {
        return [];
    }

    /**
     * The job.
     *
     * @param  JobArguments  $arguments  None.
     */
    #[\Override]
    public static function fromArguments(JobArguments $arguments): self
    {
        return new self;
    }

    /**
     * Purge.
     *
     * @param  SchedulerRuns  $runs  The run rows.
     * @param  LoggerInterface  $log  The log.
     */
    public function handle(SchedulerRuns $runs, LoggerInterface $log): void
    {
        $removed = $runs->purge();
        $log->info('Scheduler runs purged', ['removed' => $removed, 'keepDays' => SchedulerRuns::KEEP_DAYS]);
    }
}
