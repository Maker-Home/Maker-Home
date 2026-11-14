<?php

declare(strict_types=1);

namespace Tests\Feature\Scheduling;

use App\Services\Scheduling\SchedulerRuns;
use App\Support\PublicIdGenerator;
use Psr\Log\LoggerInterface;
use Tests\Support\MemoryLogger;
use Tests\TestCase;

/**
 * Every scheduled run leaves log lines (docs/design.md LOG-1, OPS-12): its start at debug, and its end
 * at info with its status, naming the job, a person's scheduled job and a built-in one alike.
 */
final class SchedulerRunLogTest extends TestCase
{
    public function test_a_run_that_succeeds_and_one_that_fails_each_log_their_start_and_their_end(): void
    {
        $log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $log);
        $this->app->forgetInstance(SchedulerRuns::class);
        $runs = $this->app->make(SchedulerRuns::class);
        $job = 'logTest.'.$this->app->make(PublicIdGenerator::class)->next()->value;

        $runs->finish($runs->start($job), null);
        $runs->finish($runs->start($job), 'It threw.');

        $this->assertSame(['Scheduled job started', 'Scheduled job ended', 'Scheduled job started', 'Scheduled job ended'], array_column($log->entries(), 'message'));
        $this->assertSame(['debug', 'info', 'debug', 'info'], array_column($log->entries(), 'level'));
        $this->assertSame([$job, 'succeeded'], [$log->entries()[1]['context']['job'], $log->entries()[1]['context']['status']]);
        $this->assertSame([$job, 'failed'], [$log->entries()[3]['context']['job'], $log->entries()[3]['context']['status']]);
    }
}
