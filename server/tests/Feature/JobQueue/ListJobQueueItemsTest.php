<?php

declare(strict_types=1);

namespace Tests\Feature\JobQueue;

use App\Enums\Catalogue\Permission;
use App\Services\JobQueue\JobQueueItems;
use App\Services\JobQueue\QueuePayloads;
use App\Support\PublicId;
use Illuminate\Contracts\Queue\Factory as QueueFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\JobQueue\BoundlessJob;

/**
 * The operation listJobQueueItems (docs/design.md section 5.5, OPS-4): the failed items, visible with
 * their attempts and error, then the items waiting or being worked, filtered by state and by type.
 */
final class ListJobQueueItemsTest extends JobQueueApiTestCase
{
    public function test_failed_waiting_and_running_items_are_listed_as_declared_and_not_stored(): void
    {
        [$adminId, $as] = $this->person();
        $this->permissions->hold($adminId, Permission::SystemJobView);
        $failedId = $this->failedItem($this->ownName('failed'));
        $waitingQueue = $this->ownName('waiting');
        $waitingId = $this->pushItem($waitingQueue);
        $runningQueue = $this->ownName('running');
        $runningId = $this->pushItem($runningQueue);
        $this->app->make(QueueFactory::class)->connection()->pop($runningQueue);

        $failed = $this->callOperation('GET', '/api/v1/jobQueueItems?state=failed&type=writeThingJob&limit=200', headers: $as);
        $waiting = $this->callOperation('GET', '/api/v1/jobQueueItems?state=waiting&type=writeThingJob&limit=200', headers: $as);
        $running = $this->callOperation('GET', '/api/v1/jobQueueItems?state=running&type=writeThingJob&limit=200', headers: $as);

        $failed->assertStatus(200);
        $this->assertSame('no-store', $failed->headers->get('Cache-Control'));
        $item = $this->itemOf($failed, $failedId);
        $this->assertSame(['writeThingJob', 'failed', QueuePayloads::TRIES, null], [$item['type'], $item['state'], $item['attempts'], $item['nextAttemptAt']]);
        $this->assertStringContainsString('The job was told to fail.', (string) $item['lastError']);
        $this->assertStringNotContainsString('/srv/', (string) $item['lastError']);
        $waitingItem = $this->itemOf($waiting, $waitingId);
        $this->assertSame(['waiting', 0, null], [$waitingItem['state'], $waitingItem['attempts'], $waitingItem['lastError']]);
        $this->assertIsString($waitingItem['nextAttemptAt']);
        $this->assertSame('running', $this->itemOf($running, $runningId)['state']);
        $this->assertNotContains($waitingId, array_column((array) $running->json('items'), 'id'));
        $this->callOperation('GET', '/api/v1/jobQueueItems?state=done', headers: $as)->assertStatus(200)->assertJsonPath('items', [])->assertJsonPath('nextCursor', null);
        $this->callOperation('GET', '/api/v1/jobQueueItems?type=noSuchType', headers: $as)->assertStatus(200)->assertJsonPath('items', []);
    }

    public function test_a_job_with_a_private_property_is_listed_and_found_waiting_and_failed(): void
    {
        [$adminId, $as] = $this->person();
        $this->permissions->hold($adminId, Permission::SystemJobView);
        $failedId = $this->failedItem($this->ownName('nulFailed'), 'fail', true);
        $waitingQueue = $this->ownName('nulWaiting');
        $waitingId = $this->pushItem($waitingQueue, 'pushed', true);
        $this->assertStringContainsString('\\u0000', (string) DB::table('jobs')->where('queue', $waitingQueue)->value('payload'), 'The payload holds an escaped NUL.');

        $all = $this->callOperation('GET', '/api/v1/jobQueueItems?limit=200', headers: $as);
        $type = $this->callOperation('GET', '/api/v1/jobQueueItems?type=boundlessJob&limit=200', headers: $as);
        $failedType = $this->callOperation('GET', '/api/v1/jobQueueItems?state=failed&type=boundlessJob&limit=200', headers: $as);
        $this->permissions->reach($adminId, $failedId);
        $this->permissions->hold($adminId, Permission::SystemJobQueueItemRetry);
        $retried = $this->callOperation('POST', '/api/v1/jobQueueItems/'.$failedId.'/retry', headers: $as);

        $all->assertStatus(200);
        $this->itemOnSomePage($all, $waitingId, $as);
        $this->assertSame(['failed', 'boundlessJob'], [$this->itemOf($type, $failedId)['state'], $this->itemOf($type, $failedId)['type']]);
        $this->assertSame('waiting', $this->itemOf($type, $waitingId)['state']);
        $this->assertStringContainsString('The boundless job was told to fail.', (string) $this->itemOf($failedType, $failedId)['lastError']);
        $this->assertNotContains($waitingId, array_column((array) $failedType->json('items'), 'id'));
        $retried->assertStatus(202)->assertJsonPath('id', $failedId)->assertJsonPath('state', 'waiting');
    }

    public function test_the_error_of_a_failed_statement_shows_no_value_it_bound(): void
    {
        [$adminId, $as] = $this->person();
        $this->permissions->hold($adminId, Permission::SystemJobView);
        $queue = $this->ownName('statement');
        $id = $this->failedItem($queue, 'statement', true);

        $item = $this->itemOf($this->callOperation('GET', '/api/v1/jobQueueItems?state=failed&type=boundlessJob&limit=200', headers: $as), $id);

        $this->assertStringContainsString(BoundlessJob::BOUND_VALUE, (string) DB::table('failed_jobs')->where('queue', $queue)->value('exception'), 'Laravel\'s own text holds the value.');
        $error = (string) $item['lastError'];
        $this->assertStringStartsWith('Illuminate\Database\QueryException: SQLSTATE[22P02]', $error);
        $this->assertStringContainsString('(SQL: select cast(? as integer))', $error);
        $this->assertStringNotContainsString(BoundlessJob::BOUND_VALUE, $error);
        $this->assertStringNotContainsString('Host', $error);
    }

    public function test_the_list_pages_from_the_failed_items_into_the_queue(): void
    {
        [$adminId, $as] = $this->person();
        $this->permissions->hold($adminId, Permission::SystemJobView);
        $this->failedItem($this->ownName('paged'));
        $queue = $this->ownName('paged');
        foreach ([1, 2, 3] as $unused) {
            $this->pushItem($queue);
        }

        // Kept to the test's own type of job: the run's database holds every job the other tests left, and
        // paging all of them three at a time would pass the admin's rate limit.
        $whole = [];
        $cursor = null;
        do {
            $page = $this->callOperation('GET', '/api/v1/jobQueueItems?type=writeThingJob&limit=200'.($cursor === null ? '' : '&cursor='.urlencode($cursor)), headers: $as)->assertStatus(200);
            $whole = [...$whole, ...array_column((array) $page->json('items'), 'id')];
            $cursor = $page->json('nextCursor');
        } while (is_string($cursor));
        $paged = [];
        $cursor = null;
        do {
            $page = $this->callOperation('GET', '/api/v1/jobQueueItems?type=writeThingJob&limit=3'.($cursor === null ? '' : '&cursor='.urlencode($cursor)), headers: $as)->assertStatus(200);
            $paged = [...$paged, ...array_column((array) $page->json('items'), 'id')];
            $cursor = $page->json('nextCursor');
        } while (is_string($cursor));

        $this->assertSame($whole, $paged);
        $this->assertGreaterThan(3, count($whole));
        foreach ($whole as $id) {
            $this->assertInstanceOf(PublicId::class, PublicId::fromText((string) $id));
        }
    }

    public function test_a_job_whose_payload_cannot_be_read_is_not_listed_and_not_counted(): void
    {
        [$adminId, $as] = $this->person();
        $this->permissions->hold($adminId, Permission::SystemJobView);
        $failedId = $this->failedItem($this->ownName('readable'));
        $counted = $this->app->make(JobQueueItems::class)->failedCount();
        $broken = [
            '{"mhJob":{"id":"'.$this->ids->next()->value.'","type":"brokenJob"',
            '{"mhJob":{"id":"'.$this->ids->next()->value.'"},"type":"brokenJob"}',
        ];
        foreach ($broken as $payload) {
            DB::table('failed_jobs')->insert(['uuid' => (string) Str::uuid(), 'connection' => 'database', 'queue' => $this->ownName('broken'), 'payload' => $payload, 'exception' => 'A broken row.', 'failed_at' => now()]);
            DB::table('jobs')->insert(['queue' => $this->ownName('broken'), 'payload' => $payload, 'attempts' => 0, 'reserved_at' => null, 'available_at' => now()->getTimestamp(), 'created_at' => now()->getTimestamp()]);
        }

        $this->assertSame($counted, $this->app->make(JobQueueItems::class)->failedCount(), 'A row whose facts cannot be read is not counted.');
        $newest = $this->callOperation('GET', '/api/v1/jobQueueItems?state=failed&limit=1', headers: $as)->assertStatus(200);
        $this->assertSame([$failedId], array_column((array) $newest->json('items'), 'id'), 'The newest failed item is the newest that can be read, on a full page.');
        foreach (['failed', 'waiting'] as $state) {
            $this->callOperation('GET', '/api/v1/jobQueueItems?state='.$state.'&type=brokenJob', headers: $as)->assertStatus(200)->assertJsonPath('items', [])->assertJsonPath('nextCursor', null);
        }
        // The rows no reader can read are taken away again, so that no other test of the run meets them.
        DB::table('failed_jobs')->whereIn('payload', $broken)->delete();
        DB::table('jobs')->whereIn('payload', $broken)->delete();
    }

    public function test_an_undeclared_input_field_is_refused(): void
    {
        [$adminId, $as] = $this->person();
        $this->permissions->hold($adminId, Permission::SystemJobView);

        $this->callOperation('GET', '/api/v1/jobQueueItems?queue=default', headers: $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['queue']]]);
        $this->callOperation('GET', '/api/v1/jobQueueItems?state=lost', headers: $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['state']]]);
    }

    public function test_the_operation_refuses_what_its_declarations_refuse(): void
    {
        [, $plain] = $this->person();

        $this->callOperation('GET', '/api/v1/jobQueueItems')->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
        $this->callOperation('GET', '/api/v1/jobQueueItems', headers: $plain)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
    }

    /**
     * One item of a list, by id, on the page answered or on one after it: the run's queue holds what
     * every other class left, so the newest item can be past the first page.
     *
     * @param  TestResponse<Response>  $response  The list's first page.
     * @param  string  $id  The item's id.
     * @param  array<string, string>  $as  The header that names the caller.
     * @return array<string, mixed>
     */
    private function itemOnSomePage(TestResponse $response, string $id, array $as): array
    {
        while (true) {
            foreach ((array) $response->json('items') as $item) {
                if (is_array($item) && ($item['id'] ?? null) === $id) {
                    /** @var array<string, mixed> $item */
                    return $item;
                }
            }
            $cursor = $response->json('nextCursor');
            if (! is_string($cursor)) {
                $this->fail("No page of the list holds the item {$id}.");
            }
            $response = $this->callOperation('GET', '/api/v1/jobQueueItems?limit=200&cursor='.rawurlencode($cursor), headers: $as);
        }
    }

    /**
     * One item of a list's answer, by id.
     *
     * @param  TestResponse<Response>  $response  The list.
     * @param  string  $id  The item's id.
     * @return array<string, mixed>
     */
    private function itemOf(TestResponse $response, string $id): array
    {
        foreach ((array) $response->json('items') as $item) {
            if (is_array($item) && ($item['id'] ?? null) === $id) {
                /** @var array<string, mixed> $item */
                return $item;
            }
        }
        $this->fail("The list does not hold the item {$id}.");
    }
}
