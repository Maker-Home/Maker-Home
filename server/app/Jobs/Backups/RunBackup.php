<?php

declare(strict_types=1);

namespace App\Jobs\Backups;

use App\Contracts\ActorContext;
use App\Contracts\Scheduling\SchedulableJob;
use App\Services\Backups\BackupMaker;
use App\Support\Backups\ScheduledFor;
use App\Support\Scheduling\JobArguments;
use App\Support\Scheduling\JobParameter;

/**
 * Makes the nightly backup (docs/design.md OPS-3, AUD-6): the database and the copy of the audit trail,
 * encrypted and sent to the destination. The backups part's service provider schedules it every night;
 * it takes no parameters, so a person may also schedule it, and a run for a person's row names that
 * person on its record. It is not a queued job: the scheduler runs it in the tick, so the run row the
 * tick writes is the backup's own. A backup that fails is recorded and reported by the run itself.
 */
final readonly class RunBackup implements SchedulableJob
{
    /**
     * The job's key.
     */
    #[\Override]
    public static function key(): string
    {
        return 'backups.runBackup';
    }

    /**
     * What it does.
     */
    #[\Override]
    public static function description(): string
    {
        return 'Backs up the database and the audit trail, encrypted, to the backup destination.';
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
     * Back up.
     *
     * @param  BackupMaker  $maker  Makes the backup.
     * @param  ActorContext  $actors  Who it is for, when a person scheduled it.
     */
    public function handle(BackupMaker $maker, ActorContext $actors): void
    {
        $maker->run(ScheduledFor::person($actors));
    }
}
