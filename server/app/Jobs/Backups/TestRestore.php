<?php

declare(strict_types=1);

namespace App\Jobs\Backups;

use App\Contracts\ActorContext;
use App\Contracts\Scheduling\SchedulableJob;
use App\Services\Backups\RestoreTester;
use App\Support\Backups\ScheduledFor;
use App\Support\Scheduling\JobArguments;
use App\Support\Scheduling\JobParameter;

/**
 * Tests a restore of a backup (OPS-3, OPS-35): taken back from the destination, restored into a scratch
 * database, checked, and dropped. The nightly backup starts it for the backup it has just made
 * ({@see RunBackup}), so each night's backup is tested as soon as it is made; it takes no parameters, so a
 * person may also schedule it, and then it tests the newest good backup. It is not a queued job: it runs
 * in the process that starts it. A test that fails is recorded and reported by the tester itself.
 */
final readonly class TestRestore implements SchedulableJob
{
    /**
     * @param  ?string  $backup  The name of the backup to test; the newest good one when null.
     */
    public function __construct(private ?string $backup = null) {}

    /**
     * The job's key.
     */
    #[\Override]
    public static function key(): string
    {
        return 'backups.testRestore';
    }

    /**
     * What it does.
     */
    #[\Override]
    public static function description(): string
    {
        return 'Restores the newest successful backup into a scratch database, checks it, and drops it.';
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
     * Test a restore.
     *
     * @param  RestoreTester  $tester  Tests it.
     * @param  ActorContext  $actors  Who it is for, when a person scheduled it.
     */
    public function handle(RestoreTester $tester, ActorContext $actors): void
    {
        $tester->test($this->backup, ScheduledFor::person($actors));
    }
}
