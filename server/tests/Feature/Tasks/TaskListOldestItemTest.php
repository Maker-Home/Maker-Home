<?php

declare(strict_types=1);

namespace Tests\Feature\Tasks;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TaskListKey;
use Carbon\CarbonImmutable;

/**
 * When the oldest item of a task list began, as listTaskLists, readTaskList and changeTaskList give it beside the count
 * (docs/design.md QUE-1, QUE-3, R106): the earliest moment of the items the caller is given, and null
 * while they are given none, so an item about a person the caller may not see moves neither field.
 */
final class TaskListOldestItemTest extends TasksTestCase
{
    public function test_the_oldest_is_the_earliest_since_of_the_items_the_caller_is_given(): void
    {
        $this->minorWithoutGuardian(14);
        $this->travel(3)->days();
        $both = $this->signedIn(self::everyPermissionOf([Area::System, Area::Members]));
        $this->giveTaskList(TaskListKey::GuardianMissing, [$both['role']], $both['headers']);
        $this->minorWithoutGuardian(13);
        $worker = $both;
        $manager = $both;

        $items = $this->itemsOf(TaskListKey::GuardianMissing, $worker['headers']);
        $earliest = min(PHP_INT_MAX, ...array_values(array_map(static fn (array $item): int => CarbonImmutable::parse($item['since'])->getTimestamp(), $items)));
        $summary = $this->summaryOf(TaskListKey::GuardianMissing, $worker['headers']);

        $this->assertSame(count($items), $summary['count']);
        $this->assertIsString($summary['oldestSince']);
        $this->assertSame($earliest, CarbonImmutable::parse($summary['oldestSince'])->getTimestamp());

        $read = $this->callOperation('GET', '/api/v1/taskLists/guardianMissing', headers: $manager['headers'])->assertStatus(200);
        $this->assertSame($summary['oldestSince'], $read->json('oldestSince'), 'The read of the list gives the same oldest.');
        $changed = $this->callOperationFromRead('PATCH', '/api/v1/taskLists/guardianMissing', ['roleIds' => [$both['role']->public_id]], $manager['headers'])->assertStatus(200);
        $this->assertSame($summary['oldestSince'], $changed->json('oldestSince'), 'So does the answer of a change.');
    }

    public function test_an_item_about_a_person_the_caller_may_not_see_moves_neither_the_count_nor_the_oldest(): void
    {
        $manager = $this->manager();
        $namesOnly = $this->signedIn([Permission::MembersPersonListView]);
        $this->giveTaskList(TaskListKey::GuardianMissing, [$namesOnly['role']], $manager['headers']);
        $this->minorWithoutGuardian(15);

        $summary = $this->summaryOf(TaskListKey::GuardianMissing, $namesOnly['headers']);

        $this->assertSame(0, $summary['count']);
        $this->assertArrayHasKey('oldestSince', $summary, 'The field is there, and null.');
        $this->assertNull($summary['oldestSince']);
    }

    /**
     * A task list as the caller's list gives it.
     *
     * @param  TaskListKey  $taskList  The task list.
     * @param  array<string, string>  $as  The caller's headers.
     * @return array<string, mixed>
     */
    private function summaryOf(TaskListKey $taskList, array $as): array
    {
        $response = $this->callOperation('GET', '/api/v1/taskLists?limit=200', headers: $as)->assertStatus(200);
        foreach ((array) $response->json('items') as $item) {
            if (is_array($item) && ($item['key'] ?? null) === $taskList->value) {
                /** @var array<string, mixed> $item */
                return $item;
            }
        }
        $this->fail('The task list is not in the caller\'s list.');
    }
}
