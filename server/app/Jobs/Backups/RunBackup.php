<?php

declare(strict_types=1);

namespace App\Jobs\Backups;

use App\Contracts\ActorContext;
use App\Contracts\Scheduling\SchedulableJob;
use App\Enums\Backups\BackupOutcome;
use App\Services\Backups\BackupMaker;
use App\Support\Backups\ScheduledFor;
use App\Support\Scheduling\JobArguments;
use App\Support\Scheduling\JobParameter;
use Illuminate\Contracts\Bus\Dispatcher;

/**
 * Makes the nightly backup (OPS-3, AUD-6): the database and the copy of the audit trail,
 * encrypted and sent to the destination, then the restore test of that backup (OPS-35). It runs every
 * night; it takes no parameters, so a person may also schedule it, and a run for a person's row names that
 * person on its record, the test's too. It is not a queued job: the scheduler runs it in the tick, so the
 * run row the tick writes is the backup's own, and the test runs after it in the same process, as a job of
 * its own ({@see TestRestore}), once the backup has ended and let go of the backup work's lock. A backup and
 * its test are two outcomes, each recorded and reported by its own run: a backup that fails is its own
 * fault and starts no test, and a test that fails never makes the backup a failed one. `mh backup run`
 * makes a backup through {@see BackupMaker} and not through this job, so it starts no test.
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
     * Back up, and test a restore of the backup when it was made.
     *
     * @param  BackupMaker  $maker  Makes the backup.
     * @param  ActorContext  $actors  Who it is for, when a person scheduled it.
     * @param  Dispatcher  $jobs  Runs the restore test.
     */
    public function handle(BackupMaker $maker, ActorContext $actors, Dispatcher $jobs): void
    {
        $backup = $maker->run(ScheduledFor::person($actors));
        if ($backup->outcome === BackupOutcome::Succeeded && $backup->name !== null) {
            $jobs->dispatchSync(new TestRestore($backup->name));
        }
    }
}
