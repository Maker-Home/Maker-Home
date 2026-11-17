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
 * Tests a restore of the newest good backup on a schedule (docs/design.md OPS-3, OPS-35): taken back from
 * the destination, restored into a scratch database, checked, and dropped. The backups part's
 * service provider schedules it every week; it takes no parameters, so a person may also schedule it. It is not
 * a queued job: the scheduler runs it in the tick. A test that fails is recorded and reported by the
 * tester itself.
 */
final readonly class TestRestore implements SchedulableJob
{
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
        $tester->test(null, ScheduledFor::person($actors));
    }
}
