<?php

declare(strict_types=1);

namespace Tests\Feature\JobQueue;

use App\Contracts\SettingsReader;
use App\Services\JobQueue\JobQueueItems;
use App\Services\JobQueue\StuckJobWatch;
use App\Support\JobQueue\QueuedJobFacts;
use App\Support\PublicIdGenerator;
use App\Support\SettingDeclarations;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\Queue\Factory as QueueFactory;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;
use Tests\Support\JobQueue\LongLimitJob;
use Tests\Support\JobQueue\WriteThingJob;
use Tests\Support\MemoryLogger;
use Tests\Support\StaticSettings;
use Tests\TestCase;

/**
 * The watch on stuck jobs (docs/design.md section 5.5, R86): a job a worker has held longer than the
 * setting allows, or than its own longer limit and the grace, is reported once, at error, and is left
 * exactly as it is, never restarted or taken back.
 */
final class StuckJobWatchTest extends TestCase
{
    public function test_a_job_held_too_long_is_reported_once_and_left_as_it_is(): void
    {
        $values = [];
        foreach ($this->app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $values[$name] = $declaration->default;
        }
        $values[StuckJobWatch::STUCK_AFTER_SETTING] = 600;
        $this->app->instance(SettingsReader::class, new StaticSettings($values));
        $log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $log);
        $queue = 'test-'.$this->app->make(PublicIdGenerator::class)->next()->value;
        DB::transaction(fn (): mixed => $this->app->make(Dispatcher::class)->dispatch((new WriteThingJob('held'))->onQueue($queue)));
        $taken = $this->app->make(QueueFactory::class)->connection()->pop($queue);
        $this->assertNotNull($taken, 'A worker has taken the job.');
        $before = DB::table('jobs')->where('queue', $queue)->first();
        $this->assertNotNull($before);
        $id = QueuedJobFacts::fromPayload((array) json_decode((string) $before->payload, true))?->id;
        $watch = $this->app->make(StuckJobWatch::class);

        $reportsOfThisJob = static fn (): array => array_values(array_filter($log->entries(), static fn (array $record): bool => $record['level'] === 'error' && ($record['context']['jobQueueItemId'] ?? null) === $id));

        // Another test's job may be held in the run's database too, so what is counted is this one's reports.
        $this->travel(599)->seconds();
        $watch->check();
        $early = count($reportsOfThisJob());
        $this->travel(2)->seconds();
        $reported = $watch->check();
        $once = count($reportsOfThisJob());
        $watch->check();
        $again = count($reportsOfThisJob());

        $this->assertSame([0, 1, 1], [$early, $once, $again]);
        $this->assertGreaterThanOrEqual(1, $reported);
        $errors = $reportsOfThisJob();
        $this->assertSame(['writeThingJob', $queue, 600], [$errors[0]['context']['kind'], $errors[0]['context']['queue'], $errors[0]['context']['allowedSeconds']]);
        $after = DB::table('jobs')->where('queue', $queue)->first();
        $this->assertEquals($before, $after, 'The watch leaves the job as the worker holds it.');
    }

    public function test_a_job_with_a_longer_limit_of_its_own_is_judged_by_it_and_not_by_the_setting(): void
    {
        $values = [];
        foreach ($this->app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $values[$name] = $declaration->default;
        }
        $this->app->instance(SettingsReader::class, new StaticSettings($values));
        $log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $log);
        $queue = 'test-'.$this->app->make(PublicIdGenerator::class)->next()->value;
        DB::transaction(fn (): mixed => $this->app->make(Dispatcher::class)->dispatch((new LongLimitJob)->onQueue($queue)));
        $this->assertNotNull($this->app->make(QueueFactory::class)->connection()->pop($queue), 'A worker has taken the job.');
        $row = DB::table('jobs')->where('queue', $queue)->first();
        $this->assertNotNull($row);
        $id = QueuedJobFacts::fromPayload((array) json_decode((string) $row->payload, true))?->id;
        $watch = $this->app->make(StuckJobWatch::class);
        $stuckIds = static fn (): array => array_map(static fn (array $stuck): string => $stuck['id']->value, $watch->stuck());
        $reportsOfThisJob = static fn (): array => array_values(array_filter($log->entries(), static fn (array $record): bool => $record['level'] === 'error' && ($record['context']['jobQueueItemId'] ?? null) === $id));
        $allowed = LongLimitJob::TIMEOUT_SECONDS + JobQueueItems::CLAIM_GRACE_SECONDS;

        $this->travel(StuckJobWatch::DEFAULT_STUCK_AFTER_SECONDS + 1)->seconds();
        $watch->check();
        $atTheSetting = [count($reportsOfThisJob()), in_array($id, $stuckIds(), true)];
        $this->travel($allowed - StuckJobWatch::DEFAULT_STUCK_AFTER_SECONDS)->seconds();
        $watch->check();
        $pastItsOwn = [count($reportsOfThisJob()), in_array($id, $stuckIds(), true)];

        $this->assertSame([0, false], $atTheSetting, 'Working within its own limit, it is not stuck.');
        $this->assertSame([1, true], $pastItsOwn, 'Past its own limit and the grace, it is.');
        $this->assertSame($allowed, $reportsOfThisJob()[0]['context']['allowedSeconds']);
    }
}
