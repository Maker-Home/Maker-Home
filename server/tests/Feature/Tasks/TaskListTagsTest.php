<?php

declare(strict_types=1);

namespace Tests\Feature\Tasks;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\TaskListKey;
use PHPUnit\Framework\Attributes\Group;

/**
 * The writes of a task list and of its items take their tag: changing a task list's settings takes the task list's,
 * assigning and unassigning an item take the item's row's, each refused without it or from a stale one, and a new item
 * leaves the task list's tag (API-26, QUE-2, QUE-3).
 *
 * The tests marked slow are out of the default run: `mh test phpunit integration --group slow`.
 */
#[Group('slow')]
final class TaskListTagsTest extends TasksTestCase
{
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
