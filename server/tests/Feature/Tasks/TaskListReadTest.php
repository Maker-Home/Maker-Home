<?php

declare(strict_types=1);

namespace Tests\Feature\Tasks;

use App\Enums\Catalogue\TaskListKey;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

/**
 * How a task list is read: a page of the gone quiet task list is read in the database a page and one more at a time,
 * and a worker who may see none of the people on the guardian missing task list is given none of their items (QUE-2,
 * API-25).
 */
final class TaskListReadTest extends TasksTestCase
{
    public function test_a_page_of_quiet_keys_reads_a_page_and_one_more_and_pages_in_the_lists_order(): void
    {
        $manager = $this->manager();
        $worker = $this->signedIn();
        $this->giveTaskList(TaskListKey::GoneQuiet, [$worker['role']], $manager['headers']);
        $this->travelTo(CarbonImmutable::now()->startOfMinute());
        $this->quietKeys($manager['headers'], 3);
        $this->travel(20)->minutes();
        // The first read stamps the worker's role as used, at most once an hour; it is not what is measured.
        $this->callOperation('GET', '/api/v1/taskLists/goneQuiet/tasks?limit=2', headers: $worker['headers'])->assertStatus(200);
        $read = $this->queriesOf(fn (): mixed => $this->callOperation('GET', '/api/v1/taskLists/goneQuiet/tasks?limit=2', headers: $worker['headers'])->assertStatus(200), 'from "integration_keys" where');
        $this->quietKeys($manager['headers'], 6);
        $this->travel(20)->minutes();

        $paged = [];
        $cursor = null;
        do {
            $response = $this->callOperation('GET', '/api/v1/taskLists/goneQuiet/tasks?limit=1'.($cursor === null ? '' : '&cursor='.urlencode($cursor)), headers: $worker['headers']);
            $response->assertStatus(200);
            $this->assertRespondsAsDeclared($response);
            foreach ((array) $response->json('items') as $item) {
                $paged[] = (string) ((array) $item)['id'];
            }
            $cursor = $response->json('nextCursor');
        } while (is_string($cursor));

        $this->assertNotSame([], array_filter($read, static fn (string $sql): bool => str_ends_with($sql, 'limit 3')), 'The keys are read a page and one more at a time.');
        $this->assertSame(array_keys($this->itemsOf(TaskListKey::GoneQuiet, $worker['headers'])), $paged, 'A page at a time is the whole list in its order.');
        $this->assertGreaterThanOrEqual(9, count($paged));
    }

    public function test_a_worker_who_may_see_none_of_the_people_on_a_task_list_is_given_none_of_their_items(): void
    {
        $manager = $this->manager();
        $worker = $this->signedIn();
        $this->giveTaskList(TaskListKey::GuardianMissing, [$worker['role']], $manager['headers']);
        foreach (range(1, 5) as $more) {
            $this->minorWithoutGuardian(13);
        }

        $this->assertSame([], $this->itemsOf(TaskListKey::GuardianMissing, $worker['headers']), 'A worker who may see none of these people is given none of their items.');
    }

    /**
     * Make keys expected to call every ten minutes.
     *
     * @param  array<string, string>  $as  A manager's headers.
     * @param  int  $howMany  How many.
     */
    private function quietKeys(array $as, int $howMany): void
    {
        foreach (range(1, $howMany) as $made) {
            $this->callOperation('POST', '/api/v1/integrationKeys', ['name' => 'Key '.$this->ids->next()->value, 'permissions' => ['system.integrationKey.view'], 'heartbeatIntervalSeconds' => 600], $as)->assertStatus(201);
        }
    }

    /**
     * The queries a call makes, all of them or those whose text holds some words.
     *
     * @param  \Closure(): mixed  $call  The call.
     * @param  ?string  $naming  Only queries whose text holds this; null for every query.
     * @return list<string>
     */
    private function queriesOf(\Closure $call, ?string $naming = null): array
    {
        /** @var \ArrayObject<int, string> $seen */
        $seen = new \ArrayObject;
        DB::listen(static function (QueryExecuted $query) use ($seen): void {
            $seen->append($query->sql);
        });
        $before = $seen->count();
        $call();
        $made = array_slice($seen->getArrayCopy(), $before);
        $seen->exchangeArray([]);

        return array_values(array_filter($made, static fn (string $sql): bool => $naming === null || str_contains($sql, $naming)));
    }
}
