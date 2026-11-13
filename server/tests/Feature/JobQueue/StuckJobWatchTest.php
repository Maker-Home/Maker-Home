<?php

declare(strict_types=1);

namespace Tests\Feature\JobQueue;

use App\Contracts\SettingsReader;
use App\Services\JobQueue\StuckJobWatch;
use App\Support\JobQueue\QueuedJobFacts;
use App\Support\PublicIdGenerator;
use App\Support\SettingDeclarations;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\Queue\Factory as QueueFactory;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;
use Tests\Support\JobQueue\WriteThingJob;
use Tests\Support\MemoryLogger;
use Tests\Support\StaticSettings;
use Tests\TestCase;

/**
 * The watch on stuck jobs (docs/design.md section 5.5): a job a worker has held longer than the setting
 * allows is reported once, at error, and is left exactly as it is, never restarted or taken back.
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
}
