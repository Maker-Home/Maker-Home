<?php

declare(strict_types=1);

namespace Tests\Feature\Tasks;

use App\Enums\Catalogue\TaskListKey;
use App\Models\People\Person;
use App\Models\Permissions\Role;
use App\Models\SignIn\SignInSession;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\Tasks\TaskListSettings;
use App\Services\Tasks\Tasks;
use App\Support\ActedBy;
use App\Support\Tasks\TaskListDeclarations;
use App\Support\Tasks\TaskSettingNames;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The items of the system faults task list as groups of repeats (docs/design.md QUE-2, LOG-5): the lines of
 * one fingerprint are one item that counts them, from its first to its newest, named by an id that stays
 * the same; a person resolves the item, which covers every line so far and is kept with who and when, and
 * a line after it makes the item again, counted from the resolution and marked with it; an item leaves by
 * age once its newest line is older than the setting; and the log lists the lines of an item by its
 * fingerprint. Each test logs lines with words of its own, so their fingerprint is theirs.
 */
final class SystemFaultGroupsTest extends TasksTestCase
{
    public function test_repeats_of_one_fingerprint_within_the_age_are_one_item_with_its_count_its_first_and_its_newest(): void
    {
        $worker = $this->systemWorker();
        $words = self::words();
        $this->travelTo(CarbonImmutable::now()->startOfMinute());
        $first = $this->logError("Could not reach {$words} after 30 seconds");
        $before = $this->itemsOf(TaskListKey::SystemFaults, $worker['headers'])[$first];
        $this->travel(1)->minutes();
        $this->logError("Could not reach {$words} after 45 seconds");
        $this->travel(1)->minutes();
        $newest = $this->logError("Could not reach {$words} after 31 seconds");

        $items = $this->itemsOf(TaskListKey::SystemFaults, $worker['headers']);
        $again = $this->itemsOf(TaskListKey::SystemFaults, $worker['headers']);

        $this->assertArrayNotHasKey($first, $items, 'The older lines are no items of their own.');
        $item = $items[$newest];
        $this->assertSame(['type' => 'logEntry', 'id' => $newest], ['type' => $item['record']['type'], 'id' => $item['record']['id']], 'The item names its newest line.');
        $this->assertSame(3, $item['count']);
        $this->assertSame(CarbonImmutable::now()->subMinutes(2)->getTimestamp(), CarbonImmutable::parse((string) $item['since'])->getTimestamp(), 'Since its first line.');
        $this->assertSame(CarbonImmutable::now()->getTimestamp(), CarbonImmutable::parse((string) $item['lastSeenAt'])->getTimestamp());
        $this->assertSame("Could not reach {$words} after 31 seconds", $item['title'], 'Titled by its newest line.');
        $this->assertNull($item['lastResolution']);
        $this->assertSame($before['id'], $item['id'], 'The same id as before the repeats.');
        $this->assertSame($item['id'], $again[$newest]['id'], 'And at every read.');
    }

    public function test_resolving_a_system_fault_removes_it_from_the_list_and_the_count_and_records_who_and_when(): void
    {
        $worker = $this->systemWorker();
        $this->travelTo(CarbonImmutable::now()->startOfSecond());
        $line = $this->logError('The sample sync failed for '.self::words());
        $item = $this->itemsOf(TaskListKey::SystemFaults, $worker['headers'])[$line];
        $count = fn (): mixed => array_column((array) $this->callOperation('GET', '/api/v1/taskLists', headers: $worker['headers'])->json('items'), 'count', 'key')['systemFaults'] ?? null;
        $before = $count();

        $resolved = $this->callOperationFromRead('POST', '/api/v1/taskLists/systemFaults/tasks/'.$item['id'].'/resolve', headers: $worker['headers']);

        $resolved->assertStatus(204);
        $this->assertSame('', (string) $resolved->getContent());
        $this->assertArrayNotHasKey($line, $this->itemsOf(TaskListKey::SystemFaults, $worker['headers']));
        $this->assertSame(((int) $before) - 1, $count(), 'It leaves the count at once.');
        $row = DB::table('task_resolutions')->where('task_list_key', 'systemFaults')->orderByDesc('id')->first();
        $this->assertNotNull($row);
        $this->assertSame([$worker['person']->id, null, 'logEntry'], [(int) $row->resolved_by_person_id, $row->resolved_by_integration_key_id, $row->record_type]);
        $this->assertSame(CarbonImmutable::now()->getTimestamp(), CarbonImmutable::parse((string) $row->resolved_at)->getTimestamp());
        $this->assertSame(1, DB::table('log_entries')->where('public_id', $line)->count(), 'The line stays as it is.');
    }

    public function test_resolving_an_item_resolves_every_occurrence_so_far_and_one_after_it_makes_the_item_again_marked_with_the_resolution(): void
    {
        $worker = $this->systemWorker();
        $words = self::words();
        $this->travelTo(CarbonImmutable::now()->startOfMinute());
        $this->logError("The sample import of {$words} stopped at row 12");
        $second = $this->logError("The sample import of {$words} stopped at row 40");
        $item = $this->itemsOf(TaskListKey::SystemFaults, $worker['headers'])[$second];
        $this->callOperationFromRead('POST', '/api/v1/taskLists/systemFaults/tasks/'.$item['id'].'/resolve', headers: $worker['headers'])->assertStatus(204);
        $resolvedAt = CarbonImmutable::now();
        $gone = $this->itemsOf(TaskListKey::SystemFaults, $worker['headers']);

        $this->travel(5)->minutes();
        $after = $this->logError("The sample import of {$words} stopped at row 7");
        $back = $this->itemsOf(TaskListKey::SystemFaults, $worker['headers'])[$after] ?? null;

        $this->assertArrayNotHasKey($second, $gone, 'Both lines are resolved.');
        $this->assertIsArray($back, 'A line after the resolution makes the item again.');
        $this->assertSame($item['id'], $back['id']);
        $this->assertSame(1, $back['count'], 'Counted from the resolution on.');
        $this->assertSame(CarbonImmutable::now()->getTimestamp(), CarbonImmutable::parse((string) $back['since'])->getTimestamp());
        $this->assertSame($worker['person']->public_id, $back['lastResolution']['by']['id'] ?? null, 'Marked with who resolved it last.');
        $this->assertSame($resolvedAt->getTimestamp(), CarbonImmutable::parse((string) ($back['lastResolution']['at'] ?? ''))->getTimestamp(), 'And when.');
    }

    public function test_a_keys_resolution_is_recorded_as_the_key_with_no_person(): void
    {
        $manager = $this->manager();
        $line = $this->logError('The sample feed of '.self::words().' was refused');
        $made = $this->callOperation('POST', '/api/v1/integrationKeys', ['name' => 'Key '.self::words(), 'permissions' => ['system.integrationKey.view']], $manager['headers']);
        $made->assertStatus(201);
        $key = $this->app->make(IntegrationKeyService::class)->find((string) $made->json('integrationKey.id'));
        $this->assertNotNull($key);
        $declaration = $this->app->make(TaskListDeclarations::class)->find(TaskListKey::SystemFaults);
        $this->assertNotNull($declaration);
        $items = $this->app->make(Tasks::class);
        $taskList = $this->app->make(TaskListSettings::class)->of($declaration);
        $detail = null;
        foreach ($items->getDetails($taskList) as $listed) {
            $detail = $listed->recordId->value === $line ? $listed : $detail;
        }
        $this->assertNotNull($detail);
        $item = $items->find($taskList, $detail->itemId()->value);
        $this->assertNotNull($item);

        $this->assertTrue(DB::transaction(static fn (): mixed => $items->resolve($item, ActedBy::key($key))));

        $row = DB::table('task_resolutions')->where('record_reference', $detail->reference())->orderByDesc('id')->first();
        $this->assertNotNull($row);
        $this->assertSame([null, $key->id], [$row->resolved_by_person_id, (int) $row->resolved_by_integration_key_id]);
        $this->assertNull($items->find($taskList, $detail->itemId()->value), 'It has left the task list.');
    }

    public function test_an_item_leaves_by_age_when_its_newest_occurrence_is_older_than_the_setting_and_not_while_a_newer_is_within_it(): void
    {
        $worker = $this->systemWorker();
        $words = self::words();
        $this->travelTo(CarbonImmutable::now()->startOfMinute());
        $this->logError("The sample mailbox {$words} is full");
        $this->travel(TaskSettingNames::DEFAULT_FAULT_HOURS - 1)->hours();
        $newer = $this->logError("The sample mailbox {$words} is full");
        $this->travel(2)->hours();
        $this->callers->proveSecondFactor($worker['session']);
        $kept = $this->itemsOf(TaskListKey::SystemFaults, $worker['headers'])[$newer] ?? null;
        $this->travel(TaskSettingNames::DEFAULT_FAULT_HOURS - 1)->hours();
        $this->callers->proveSecondFactor($worker['session']);
        $gone = $this->itemsOf(TaskListKey::SystemFaults, $worker['headers']);

        $this->assertIsArray($kept, 'Its first line is past the age, and a newer one is within it.');
        $this->assertSame(2, $kept['count'], 'The older line stays counted while the item stays.');
        $this->assertArrayNotHasKey($newer, $gone, 'Its newest line is past the age.');
    }

    public function test_the_log_lists_the_lines_of_an_items_fingerprint(): void
    {
        $manager = $this->manager();
        $this->giveTaskList(TaskListKey::SystemFaults, [$manager['role']], $manager['headers']);
        $words = self::words();
        $first = $this->logError("The sample printer {$words} jammed on page 3");
        $second = $this->logError("The sample printer {$words} jammed on page 9");
        $other = $this->logError('The sample printer '.self::words().' jammed on page 3');
        $item = $this->itemsOf(TaskListKey::SystemFaults, $manager['headers'])[$second];

        $listed = $this->callOperation('GET', '/api/v1/logEntries?fingerprint='.$item['fingerprint'], headers: $manager['headers']);

        $listed->assertStatus(200);
        $this->assertRespondsAsDeclared($listed);
        $this->assertSame([$second, $first], array_column((array) $listed->json('items'), 'id'), 'The item\'s lines, newest first, and no other.');
        $this->assertNotContains($other, array_column((array) $listed->json('items'), 'id'));
        $this->assertSame($item['fingerprint'], $listed->json('items.0.fingerprint'));
    }

    /**
     * A person who works the system faults task list.
     *
     * @return array{person: Person, role: Role, headers: array<string, string>, session: SignInSession}
     */
    private function systemWorker(): array
    {
        $worker = $this->signedIn();
        $this->giveTaskList(TaskListKey::SystemFaults, [$worker['role']], $this->manager()['headers']);

        return $worker;
    }
}
