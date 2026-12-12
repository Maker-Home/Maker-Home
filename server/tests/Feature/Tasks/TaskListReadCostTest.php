<?php

declare(strict_types=1);

namespace Tests\Feature\Tasks;

use App\Contracts\Notifications\ChatAccounts;
use App\Enums\Catalogue\TaskListKey;
use App\Enums\Notifications\LinkedBy;
use App\Enums\People\SuppressionReason;
use App\Models\People\ContactPoint;
use App\Models\People\Person;
use App\Services\Notifications\SuppressionListService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

/**
 * What one read of a task list costs (docs/design.md QUE-2; the API's rule that every list has a limit on
 * what one call costs): a page of the gone quiet task list is read in the database, so its queries do not
 * grow with the task list and its pages go on in the order of the whole list; the guardian missing task list asks
 * the audit trail once for every young person on it; and a page of the guardian missing and unreachable
 * task lists, and the home's counts, read no more however many people are on them.
 */
final class TaskListReadCostTest extends TasksTestCase
{
    public function test_a_page_of_quiet_keys_costs_the_same_however_many_keys_are_quiet_and_pages_in_the_lists_order(): void
    {
        $manager = $this->manager();
        $worker = $this->signedIn();
        $this->giveTaskList(TaskListKey::GoneQuiet, [$worker['role']], $manager['headers']);
        $this->travelTo(CarbonImmutable::now()->startOfMinute());
        $this->quietKeys($manager['headers'], 3);
        $this->travel(20)->minutes();
        // The first read stamps the worker's role as used, at most once an hour; it is not what is measured.
        $this->callOperation('GET', '/api/v1/taskLists/goneQuiet/tasks?limit=2', headers: $worker['headers'])->assertStatus(200);
        $few = $this->queriesOf(fn (): mixed => $this->callOperation('GET', '/api/v1/taskLists/goneQuiet/tasks?limit=2', headers: $worker['headers'])->assertStatus(200));
        $read = $this->queriesOf(fn (): mixed => $this->callOperation('GET', '/api/v1/taskLists/goneQuiet/tasks?limit=2', headers: $worker['headers'])->assertStatus(200), 'from "integration_keys" where');
        $this->quietKeys($manager['headers'], 6);
        $this->travel(20)->minutes();

        $many = $this->queriesOf(fn (): mixed => $this->callOperation('GET', '/api/v1/taskLists/goneQuiet/tasks?limit=2', headers: $worker['headers'])->assertStatus(200));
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

        $this->assertSame(count($few), count($many), 'A page reads no more with more keys quiet.');
        $this->assertNotSame([], array_filter($read, static fn (string $sql): bool => str_ends_with($sql, 'limit 3')), 'The keys are read a page and one more at a time.');
        $this->assertSame(array_keys($this->itemsOf(TaskListKey::GoneQuiet, $worker['headers'])), $paged, 'A page at a time is the whole list in its order.');
        $this->assertGreaterThanOrEqual(9, count($paged));
    }

    public function test_the_guardian_missing_task_list_asks_the_audit_trail_once_however_many_young_people_are_on_it(): void
    {
        $worker = $this->worker();
        $this->giveTaskList(TaskListKey::GuardianMissing, [$worker['role']], $this->manager()['headers']);
        $this->minorWithoutGuardian(13);
        $read = fn (): mixed => $this->callOperation('GET', '/api/v1/taskLists/guardianMissing/tasks?limit=200', headers: $worker['headers'])->assertStatus(200);
        $few = $this->queriesOf($read, 'audit_entries');
        foreach (range(1, 3) as $more) {
            $this->addGuardian($this->minorWithoutGuardian(13));
            $this->minorWithoutGuardian(13);
        }

        $many = $this->queriesOf($read, 'audit_entries');

        $this->assertSame(count($few), count($many));
    }

    public function test_a_page_and_the_homes_counts_of_the_task_lists_about_people_cost_the_same_however_many_people_are_on_them(): void
    {
        $worker = $this->worker();
        $manager = $this->manager();
        $this->giveTaskList(TaskListKey::GuardianMissing, [$worker['role']], $manager['headers']);
        $this->giveTaskList(TaskListKey::Unreachable, [$worker['role']], $manager['headers']);
        $chat = $this->transport(['carriesChat']);
        $this->unreachable();
        $tie = fn (): mixed => DB::transaction(fn (): mixed => $this->app->make(ChatAccounts::class)->link($this->unreachable(), $chat, 'U'.strtoupper(bin2hex(random_bytes(5))), LinkedBy::Hand));
        $tie();
        $this->minorWithoutGuardian(13);
        $read = function () use ($worker): void {
            $this->callOperation('GET', '/api/v1/taskLists/guardianMissing/tasks?limit=1', headers: $worker['headers'])->assertStatus(200);
            $this->callOperation('GET', '/api/v1/taskLists/unreachable/tasks?limit=1', headers: $worker['headers'])->assertStatus(200);
            $this->callOperation('GET', '/api/v1/taskLists', headers: $worker['headers'])->assertStatus(200);
        };
        // The first read stamps the worker's role as used, at most once an hour; it is not what is measured.
        $read();
        $few = $this->queriesOf($read);
        $before = [count($this->itemsOf(TaskListKey::GuardianMissing, $worker['headers'])), count($this->itemsOf(TaskListKey::Unreachable, $worker['headers']))];
        foreach (range(1, 3) as $more) {
            $this->minorWithoutGuardian(13);
            $this->addGuardian($this->minorWithoutGuardian(14));
            $this->unreachable();
            $tie();
        }

        $many = $this->queriesOf($read);

        $this->assertSame([$before[0] + 3, $before[1] + 3], [count($this->itemsOf(TaskListKey::GuardianMissing, $worker['headers'])), count($this->itemsOf(TaskListKey::Unreachable, $worker['headers']))], 'The task lists hold the people made.');
        $this->assertSame(count($few), count($many), 'A page of one item of each, and the home, read no more with more people on them.');
    }

    public function test_a_page_and_the_homes_count_cost_the_same_however_many_people_for_a_worker_who_sees_only_some_of_them(): void
    {
        $manager = $this->manager();
        $worker = $this->signedIn();
        $this->giveTaskList(TaskListKey::GuardianMissing, [$worker['role']], $manager['headers']);
        $this->minorWithoutGuardian(13);
        $read = function () use ($worker): void {
            $this->callOperation('GET', '/api/v1/taskLists/guardianMissing/tasks?limit=1', headers: $worker['headers'])->assertStatus(200);
            $this->callOperation('GET', '/api/v1/taskLists', headers: $worker['headers'])->assertStatus(200);
        };
        // The first read stamps the worker's role as used, at most once an hour; it is not what is measured.
        $read();
        $few = $this->queriesOf($read);
        foreach (range(1, 4) as $more) {
            $this->minorWithoutGuardian(13);
        }

        $many = $this->queriesOf($read);

        $this->assertSame([], $this->itemsOf(TaskListKey::GuardianMissing, $worker['headers']), 'A worker who may see none of these people is given none of their items.');
        $this->assertSame(count($few), count($many), 'A page and the home read no more with more people on them.');
    }

    /**
     * A person whose email address for messages is on the do-not-send list.
     */
    private function unreachable(): Person
    {
        $person = $this->people->person();
        $email = (string) (new ContactPoint)->newQuery()->where('person_id', $person->id)->where('for_messages', true)->where('type', 'email')->value('value');
        $this->assertTrue(DB::transaction(fn (): bool => $this->app->make(SuppressionListService::class)->add($email, SuppressionReason::Bounced, null)));

        return $person;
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
