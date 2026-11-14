<?php

declare(strict_types=1);

namespace Tests\Feature\JobQueue;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Jobs\Imports\RunImport;
use App\Services\JobQueue\JobQueueItems;
use App\Support\JobQueue\QueuedJobFacts;
use App\Support\JobQueue\QueueItem;
use App\Support\Refusal;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\Queue\Factory as QueueFactory;
use Illuminate\Support\Facades\DB;

/**
 * The operation retryJobQueueItem (docs/design.md section 5.5, SEC-10): a failed item waits in its queue
 * again with no attempts behind it and keeps its id; an item that has not failed is refused; an item the
 * caller cannot reach is answered exactly as one that does not exist.
 */
final class RetryJobQueueItemTest extends JobQueueApiTestCase
{
    public function test_a_failed_item_waits_again_keeps_its_id_and_runs(): void
    {
        [$adminId, $as] = $this->person();
        $this->permissions->hold($adminId, Permission::SystemJobRetry);
        $queue = $this->ownName('retried');
        $id = $this->failedItem($queue);
        $this->permissions->reach($adminId, $id);

        $response = $this->callOperation('POST', '/api/v1/jobQueueItems/'.$id.'/retries', headers: $as);

        $response->assertStatus(202)->assertJsonPath('id', $id)->assertJsonPath('state', 'waiting')
            ->assertJsonPath('attempts', 0)->assertJsonPath('lastError', null);
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame(0, DB::table('failed_jobs')->where('queue', $queue)->count());
        $this->assertSame(1, DB::table('jobs')->where('queue', $queue)->count());
        $this->callOperation('POST', '/api/v1/jobQueueItems/'.$id.'/retries', headers: $as)
            ->assertStatus(409)->assertJsonPath('error.code', 'notFailed');
        [$exitCode] = $this->runCommand('queue:work', ['--queue' => $queue, '--once' => true, '--sleep' => 0]);
        $this->assertSame(0, $exitCode);
        $row = DB::table('jobs')->where('queue', $queue)->first();
        $this->assertNotNull($row);
        $this->assertSame(1, (int) $row->attempts, 'The item was tried again from its first attempt.');
    }

    public function test_a_second_retry_of_an_item_read_as_failed_is_refused_and_pushes_nothing(): void
    {
        $queue = $this->ownName('twice');
        $id = $this->failedItem($queue);
        $items = $this->app->make(JobQueueItems::class);
        $failed = $items->find($id);
        $this->assertInstanceOf(QueueItem::class, $failed);

        $first = DB::transaction(static fn (): QueueItem|Refusal => $items->retry($failed));
        $second = DB::transaction(static fn (): QueueItem|Refusal => $items->retry($failed));

        $this->assertInstanceOf(QueueItem::class, $first);
        $this->assertInstanceOf(Refusal::class, $second);
        $this->assertSame(RefusalCode::NotFailed, $second->code);
        $this->assertSame(1, DB::table('jobs')->where('queue', $queue)->count(), 'The item is on the queue once.');
    }

    public function test_an_item_the_caller_cannot_reach_is_answered_as_one_that_does_not_exist(): void
    {
        [$adminId, $as] = $this->person();
        $this->permissions->hold($adminId, Permission::SystemJobRetry);
        $queue = $this->ownName('unreached');
        $id = $this->failedItem($queue);

        $notTheirs = $this->callOperation('POST', '/api/v1/jobQueueItems/'.$id.'/retries', headers: $as);
        $missing = $this->callOperation('POST', '/api/v1/jobQueueItems/'.$this->ids->next()->value.'/retries', headers: $as);
        $malformed = $this->callOperation('POST', '/api/v1/jobQueueItems/notAnId/retries', headers: $as);

        $notTheirs->assertStatus(404);
        $missing->assertStatus(404);
        $malformed->assertStatus(404);
        $this->assertSame($missing->getContent(), $notTheirs->getContent());
        $this->assertSame(1, DB::table('failed_jobs')->where('queue', $queue)->count());
    }

    public function test_an_import_run_that_failed_on_the_default_connection_is_tried_again_on_its_own(): void
    {
        // A run pushed before runs had a connection of their own, taken by a worker that was killed, and
        // taken again once the default connection handed it on: its one try was spent, so it failed.
        $queue = $this->ownName('importRun');
        DB::transaction(fn (): mixed => $this->app->make(Dispatcher::class)->dispatch((new RunImport('h4Tq9ZsLw2RxK7nVb5McJs', 1800))->onConnection('database')->onQueue($queue)));
        $this->assertNotNull($this->app->make(QueueFactory::class)->connection('database')->pop($queue));
        $this->travel((int) config('queue.connections.database.retry_after') + 1)->seconds();
        [$exitCode, $output] = $this->runCommand('queue:work', ['connection' => 'database', '--queue' => $queue, '--once' => true, '--sleep' => 0]);
        $this->assertSame(0, $exitCode, $output);
        $this->travelBack();
        $failed = DB::table('failed_jobs')->where('queue', $queue)->first();
        $this->assertNotNull($failed);
        $this->assertSame('database', $failed->connection);
        $id = QueuedJobFacts::fromPayload((array) json_decode((string) $failed->payload, true))?->id;
        $this->assertIsString($id);
        $items = $this->app->make(JobQueueItems::class);
        $item = $items->find($id);
        $this->assertInstanceOf(QueueItem::class, $item);

        $retried = DB::transaction(static fn (): QueueItem|Refusal => $items->retry($item));

        $this->assertInstanceOf(QueueItem::class, $retried);
        $this->assertSame(0, DB::table('jobs')->where('queue', $queue)->count(), 'Not back on the queue it failed on.');
        $waiting = DB::table('jobs')->where('queue', RunImport::CONNECTION)->whereNull('reserved_at')->get(['payload'])
            ->filter(static fn (object $row): bool => QueuedJobFacts::fromPayload((array) json_decode((string) $row->payload, true))?->id === $id);
        $this->assertCount(1, $waiting, 'It waits on the queue of import runs, which only the import worker drains.');
    }

    public function test_an_undeclared_input_field_is_refused(): void
    {
        [$adminId, $as] = $this->person();
        $this->permissions->hold($adminId, Permission::SystemJobRetry);
        $queue = $this->ownName('undeclared');
        $id = $this->failedItem($queue);
        $this->permissions->reach($adminId, $id);

        $this->callOperation('POST', '/api/v1/jobQueueItems/'.$id.'/retries', ['queue' => 'other'], $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['queue']]]);
        $this->assertSame(1, DB::table('failed_jobs')->where('queue', $queue)->count());
    }

    public function test_the_operation_refuses_what_its_declarations_refuse(): void
    {
        $id = $this->pushItem($this->ownName('refused'));
        [, $plain] = $this->person();
        [$memberId, $personal] = $this->person(TokenScope::PersonalToken);
        $this->permissions->hold($memberId, Permission::SystemJobRetry);

        $this->callOperation('POST', '/api/v1/jobQueueItems/'.$id.'/retries')->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
        $this->callOperation('POST', '/api/v1/jobQueueItems/'.$id.'/retries', headers: $plain)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('POST', '/api/v1/jobQueueItems/'.$id.'/retries', headers: $personal)->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
    }
}
