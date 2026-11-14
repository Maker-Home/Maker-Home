<?php

declare(strict_types=1);

namespace Tests\Feature\JobQueue;

use App\Listeners\JobQueue\ActAsQueuedJob;
use App\Support\PublicIdGenerator;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;
use Tests\Support\Audit\AuditTestTables;
use Tests\Support\JobQueue\WriteThingJob;
use Tests\Support\MemoryLogger;
use Tests\TestCase;

/**
 * Every queued job leaves log lines (docs/design.md LOG-1, LOG-2): its start at debug, and its end at
 * info with how it ended, each carrying the job in the Context. The test pushes onto a queue of its own.
 */
final class QueuedJobLogTest extends TestCase
{
    public function test_a_job_a_worker_takes_logs_its_start_and_that_it_was_done(): void
    {
        AuditTestTables::ensure();
        $queue = 'test-'.$this->app->make(PublicIdGenerator::class)->next()->value;
        DB::transaction(fn (): mixed => $this->app->make(Dispatcher::class)->dispatch((new WriteThingJob('logged-'.$queue))->onQueue($queue)));
        $log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $log);
        $this->app->forgetInstance(ActAsQueuedJob::class);

        $exitCode = $this->app->make(Kernel::class)->call('queue:work', ['--queue' => $queue, '--once' => true, '--sleep' => 0, '--tries' => 0]);

        $this->assertSame(0, $exitCode);
        $lines = array_values(array_filter($log->entries(), static fn (array $entry): bool => str_starts_with($entry['message'], 'Queued job')));
        $this->assertSame([['debug', 'Queued job started'], ['info', 'Queued job ended']], array_map(static fn (array $entry): array => [$entry['level'], $entry['message']], $lines));
        $this->assertSame(['done', 1], [$lines[1]['context']['outcome'], $lines[1]['context']['attempt']]);
    }
}
