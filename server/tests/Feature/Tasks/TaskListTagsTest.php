<?php

declare(strict_types=1);

namespace Tests\Feature\Tasks;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\TaskListKey;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Api\GuardedWrites;

/**
 * The writes of a task list and of its items take their tag (docs/design.md API-26, QUE-2, QUE-3), the clock
 * stopped: changing a task list's settings takes the task list's tag, and assigning an item and unassigning it take the
 * tag of the item's row, since an item has no read of one. Each is refused without the tag, and from a tag
 * another change moved past, with nothing written, and taken from the current one, answering the record with
 * its new tag. How many items a task list holds is worked out at each read, so a new item leaves its tag.
 *
 * Its tests take seconds, so they are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
#[Group('slow')]
final class TaskListTagsTest extends TasksTestCase
{
    use GuardedWrites;

    public function test_a_change_of_a_task_list_is_refused_without_the_tag_and_from_a_stale_one_and_taken_from_the_current_one(): void
    {
        $manager = $this->manager();
        $read = '/api/v1/taskLists/'.TaskListKey::GoneQuiet->value;
        $was = $this->callOperation('GET', $read, headers: $manager['headers'])->assertStatus(200);
        $roles = [$this->worker()['role']->public_id, $this->worker()['role']->public_id];
        $writes = ['changeTaskList' => [
            'record' => static fn (): string => $read,
            'write' => fn (string $read, array $headers): TestResponse => $this->callOperation('PATCH', $read, ['roleIds' => [$roles[0]]], $headers),
            'meanwhile' => function (string $read) use ($manager, $roles): void {
                $this->callOperationFromRead('PATCH', $read, ['roleIds' => [$roles[1]]], $manager['headers'])->assertStatus(200);
            },
            'stored' => static fn (): array => DB::table('task_list_roles')->orderBy('id')->get()->map(static fn (object $row): array => (array) $row)->all(),
        ]];

        try {
            $this->assertRefusedWithoutTag($writes, $manager['headers']);
            $this->assertStaleRefusedAndCurrentTaken($writes, $manager['headers']);
        } finally {
            $this->callOperationFromRead('PATCH', $read, ['roleIds' => $was->json('roleIds'), 'posting' => $was->json('posting')], $manager['headers'])->assertStatus(200);
        }
    }

    public function test_an_assignment_and_an_unassignment_are_refused_without_the_items_tag_and_from_a_stale_one_and_taken_from_the_current_one(): void
    {
        $worker = $this->worker();
        $this->giveTaskList(TaskListKey::GuardianMissing, [$worker['role']], $this->manager()['headers']);
        $list = '/api/v1/taskLists/'.TaskListKey::GuardianMissing->value.'/tasks';
        $item = fn (): string => $list.'/'.$this->minorWithoutGuardian()->public_id;
        $assigned = function () use ($item, $worker): string {
            $read = $item();
            $this->callOperationFromRead('PUT', $read.'/assignee', ['personId' => $worker['person']->public_id], $worker['headers'])->assertStatus(200);

            return $read;
        };
        $noted = function (string $read) use ($worker): void {
            $this->callOperation('POST', $read.'/notes', ['text' => 'Called the family.'], $worker['headers'])->assertStatus(201);
        };
        $stored = static fn (string $read): array => DB::table('task_assignments')->where('record_reference', basename($read))->get()->map(static fn (object $row): array => (array) $row)->all();
        $writes = [
            'setTaskAssignee' => ['record' => $item, 'write' => fn (string $read, array $headers): TestResponse => $this->callOperation('PUT', $read.'/assignee', ['personId' => $worker['person']->public_id], $headers), 'meanwhile' => $noted, 'stored' => $stored, 'row' => $list],
            'clearTaskAssignee' => ['record' => $assigned, 'write' => fn (string $read, array $headers): TestResponse => $this->callOperation('DELETE', $read.'/assignee', headers: $headers), 'meanwhile' => $noted, 'stored' => $stored, 'row' => $list],
        ];

        $this->assertRefusedWithoutTag($writes, $worker['headers']);
        $this->assertStaleRefusedAndCurrentTaken($writes, $worker['headers']);
    }

    public function test_a_new_item_changes_the_count_of_a_task_list_and_leaves_its_tag(): void
    {
        $manager = $this->signedIn(self::everyPermissionOf([Area::System, Area::Members]));
        $this->giveTaskList(TaskListKey::GuardianMissing, [$manager['role']], $manager['headers']);
        $read = '/api/v1/taskLists/'.TaskListKey::GuardianMissing->value;
        $before = $this->callOperation('GET', $read, headers: $manager['headers'])->assertStatus(200);

        $this->minorWithoutGuardian();

        $after = $this->callOperation('GET', $read, headers: $manager['headers'])->assertStatus(200);
        $this->assertNotSame($before->json('count'), $after->json('count'));
        $this->assertSame($before->json('etag'), $after->json('etag'));
    }
}
