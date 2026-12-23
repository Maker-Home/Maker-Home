<?php

declare(strict_types=1);

namespace Tests\Feature\JobQueue;

use App\Contracts\ActorContext;
use App\Enums\LogContextKey;
use App\Services\JobQueue\QueuePayloads;
use App\Support\JobQueue\QueuedJobDetails;
use App\Support\PublicIdGenerator;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Log\Context\Repository;
use Illuminate\Support\Facades\DB;
use Tests\Support\Audit\AuditTestTables;
use Tests\Support\FakeActorContext;
use Tests\Support\JobQueue\BoundlessJob;
use Tests\Support\JobQueue\WriteThingJob;
use Tests\TestCase;

/**
 * The job queue (`docs/reference/architecture.md`, AUD-4, LOG-2): Laravel's on the database, so a job pushed
 * inside a transaction commits with it; each job carries its id, its request id and the person who caused
 * it into the worker, where what it writes is audited as the system's doing for that person; and a job is
 * tried a bounded number of times with growing delays, then kept in `failed_jobs`.
 *
 * Each test pushes onto a queue of its own and drives the worker with `queue:work --once`, which takes
 * only that queue's jobs.
 */
final class JobQueueTest extends TestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        AuditTestTables::ensure();
    }

    public function test_a_job_pushed_in_a_change_that_rolls_back_leaves_no_job(): void
    {
        $queue = $this->ownQueue();

        DB::beginTransaction();
        $this->push(new WriteThingJob('rolledBack'), $queue);
        $this->assertSame(1, DB::table('jobs')->where('queue', $queue)->count());
        DB::rollBack();
        $this->assertSame(0, DB::table('jobs')->where('queue', $queue)->count());

        DB::transaction(fn (): mixed => $this->push(new WriteThingJob('committed'), $queue));
        $this->assertSame(1, DB::table('jobs')->where('queue', $queue)->count());
    }

    public function test_a_job_carries_its_request_and_its_person_into_the_worker_where_its_write_is_audited_as_the_systems(): void
    {
        $queue = $this->ownQueue();
        $name = 'thing-'.$this->app->make(PublicIdGenerator::class)->next()->value;
        $requestId = $this->app->make(PublicIdGenerator::class)->next()->value;
        $personId = $this->app->make(PublicIdGenerator::class)->next()->value;
        $this->app->make(Repository::class)->add(LogContextKey::RequestId->value, $requestId);
        $actors = $this->app->make(ActorContext::class);

        $actors->actingAs(FakeActorContext::person($personId, $requestId), fn (): mixed => DB::transaction(fn (): mixed => $this->push(new WriteThingJob($name), $queue)));
        $payload = json_decode((string) DB::table('jobs')->where('queue', $queue)->value('payload'), true);
        $this->assertIsArray($payload);
        $details = QueuedJobDetails::fromPayload($payload);
        $this->assertNotNull($details);
        $this->assertSame([$requestId, $personId, 'writeThingJob'], [$details->requestId, $details->forPersonId, $details->type]);
        $this->assertSame([QueuePayloads::TRIES, '10,60,300,1800'], [$payload['maxTries'], $payload['backoff']]);

        $this->app->make(Repository::class)->forget(LogContextKey::RequestId->value);
        $this->work($queue);

        $thing = DB::table('audit_test_things')->where('name', $name)->first();
        $this->assertNotNull($thing);
        $entry = DB::table('audit_entries')->where('record_type', 'auditedThing')->where('record_public_id', $thing->public_id)->first();
        $this->assertNotNull($entry);
        $this->assertSame(['job', 'system', $personId, 'queuedJob:writeThingJob', $requestId, null],
            [$entry->actor_origin, $entry->actor_type, $entry->for_person_id, $entry->cause, $entry->request_id, $entry->actor_person_id]);
        $this->assertNull($actors->current(), 'The job\'s actor does not carry past the job.');
        $this->assertSame(0, DB::table('jobs')->where('queue', $queue)->count());
    }

    public function test_a_failing_job_is_tried_with_growing_delays_and_ends_in_failed_jobs_with_its_attempts(): void
    {
        $queue = $this->ownQueue();
        DB::transaction(fn (): mixed => $this->push(new WriteThingJob('fail'), $queue));
        $id = QueuedJobDetails::fromPayload((array) json_decode((string) DB::table('jobs')->where('queue', $queue)->value('payload'), true))?->id;
        $this->assertIsString($id);

        $this->freezeSecond();
        $delays = [];
        for ($attempt = 1; $attempt < QueuePayloads::TRIES; $attempt++) {
            $this->work($queue);
            $row = DB::table('jobs')->where('queue', $queue)->first();
            $this->assertNotNull($row, "The job waits again after attempt {$attempt}.");
            $this->assertSame($attempt, (int) $row->attempts);
            $delays[] = (int) $row->available_at - now()->getTimestamp();
            $this->travelTo(now()->setTimestamp((int) $row->available_at));
        }
        $this->work($queue);

        $this->assertSame(QueuePayloads::BACKOFF_SECONDS, $delays);
        $this->assertSame(0, DB::table('jobs')->where('queue', $queue)->count());
        $failed = DB::table('failed_jobs')->where('queue', $queue)->first();
        $this->assertNotNull($failed);
        $details = QueuedJobDetails::fromPayload((array) json_decode((string) $failed->payload, true));
        $this->assertSame([$id, QueuePayloads::TRIES], [$details?->id, $details?->attempts]);
        $this->assertStringContainsString('The job was told to fail.', (string) $failed->exception);
    }

    public function test_a_job_that_sets_no_bounds_is_given_the_queues_and_ends_in_failed_jobs(): void
    {
        $queue = $this->ownQueue();
        DB::transaction(fn (): mixed => $this->push(new BoundlessJob('fail'), $queue));
        $payload = json_decode((string) DB::table('jobs')->where('queue', $queue)->value('payload'), true);
        $this->assertIsArray($payload);
        $this->assertSame([QueuePayloads::TRIES, '10,60,300,1800'], [$payload['maxTries'], $payload['backoff']]);

        $this->freezeSecond();
        $delays = [];
        for ($attempt = 1; $attempt < QueuePayloads::TRIES; $attempt++) {
            $this->work($queue);
            $row = DB::table('jobs')->where('queue', $queue)->first();
            $this->assertNotNull($row, "The job waits again after attempt {$attempt}, where the worker alone would try it once.");
            $delays[] = (int) $row->available_at - now()->getTimestamp();
            $this->travelTo(now()->setTimestamp((int) $row->available_at));
        }
        $this->work($queue);

        $this->assertSame(QueuePayloads::BACKOFF_SECONDS, $delays);
        $this->assertSame(0, DB::table('jobs')->where('queue', $queue)->count());
        $failed = DB::table('failed_jobs')->where('queue', $queue)->first();
        $this->assertNotNull($failed);
        $this->assertSame(QueuePayloads::TRIES, QueuedJobDetails::fromPayload((array) json_decode((string) $failed->payload, true))?->attempts);
    }

    /**
     * A queue no other test uses.
     */
    private function ownQueue(): string
    {
        return 'test-'.$this->app->make(PublicIdGenerator::class)->next()->value;
    }

    /**
     * Push a job onto a queue.
     *
     * @param  WriteThingJob|BoundlessJob  $job  The job.
     * @param  string  $queue  The queue.
     */
    private function push(WriteThingJob|BoundlessJob $job, string $queue): mixed
    {
        return $this->app->make(Dispatcher::class)->dispatch($job->onQueue($queue));
    }

    /**
     * Let a worker take one job from a queue, as the worker container does.
     *
     * @param  string  $queue  The queue.
     */
    private function work(string $queue): void
    {
        [$exitCode, $output] = $this->runCommand('queue:work', ['--queue' => $queue, '--once' => true, '--sleep' => 0, '--tries' => 0]);
        $this->assertSame(0, $exitCode, $output);
    }
}
