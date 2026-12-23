<?php

declare(strict_types=1);

namespace Tests\Feature\JobQueue;

use App\Services\JobQueue\JobQueueItems;
use App\Services\JobQueue\QueuePayloads;
use App\Support\JobQueue\QueuedJobDetails;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Scheduling\JobsTestCase;
use Tests\Support\JobQueue\BoundlessJob;
use Tests\Support\JobQueue\WriteThingJob;

/**
 * The base of the tests of the job queue's operations: items made the way they are in production, by pushing a job onto
 * a queue of the test's own and letting a worker take it.
 */
abstract class JobQueueApiTestCase extends JobsTestCase
{
    /**
     * Push a job onto a queue, committed.
     *
     * @param  string  $queue  The queue.
     * @param  string  $name  The job's name; `fail` makes it fail at every attempt.
     * @param  bool  $boundless  Push a job that is not the queue's base and keeps its data in a private
     *                           property, whose payload holds an escaped NUL.
     * @return string The item's id.
     */
    protected function pushItem(string $queue, string $name = 'pushed', bool $boundless = false): string
    {
        $job = $boundless ? new BoundlessJob($name) : new WriteThingJob($name);
        DB::transaction(fn (): mixed => $this->app->make(Dispatcher::class)->dispatch($job->onQueue($queue)));
        $id = QueuedJobDetails::fromPayload((array) json_decode((string) DB::table('jobs')->where('queue', $queue)->orderByDesc('id')->value('payload'), true))?->id;
        $this->assertIsString($id);

        return $id;
    }

    /**
     * Push a job that fails, and let a worker try it until it has failed for good. The test's worker
     * serves the queue, so the item can be tried again onto it.
     *
     * @param  string  $queue  The queue.
     * @param  string  $name  How it fails: `fail` throws, `statement` runs a statement the database refuses.
     * @param  bool  $boundless  Push a job that is not the queue's base, as {@see pushItem()}.
     * @return string The item's id.
     */
    protected function failedItem(string $queue, string $name = 'fail', bool $boundless = false): string
    {
        $this->serve($queue);
        $id = $this->pushItem($queue, $name, $boundless);
        for ($attempt = 1; $attempt <= QueuePayloads::TRIES; $attempt++) {
            [$exitCode, $output] = $this->runCommand('queue:work', ['--queue' => $queue, '--once' => true, '--sleep' => 0]);
            $this->assertSame(0, $exitCode, $output);
            $availableAt = DB::table('jobs')->where('queue', $queue)->value('available_at');
            if (is_numeric($availableAt)) {
                $this->travelTo(now()->setTimestamp((int) $availableAt));
            }
        }
        $this->travelBack();
        $this->assertSame(1, DB::table('failed_jobs')->where('queue', $queue)->count());

        return $id;
    }

    /**
     * Let the test's own worker serve a queue, as the system's workers serve theirs: a failed item is tried
     * again only onto a queue a worker takes.
     *
     * @param  string  $queue  The queue.
     */
    protected function serve(string $queue): void
    {
        $served = $this->app->make(JobQueueItems::class)->servedQueues;
        $this->app->when(JobQueueItems::class)->needs('$servedQueues')->give(static fn (): array => array_values(array_unique([...$served, $queue])));
        $this->app->forgetInstance(JobQueueItems::class);
    }
}
