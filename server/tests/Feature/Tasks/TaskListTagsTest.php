<?php

declare(strict_types=1);

namespace Tests\Feature\Tasks;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\TaskListKey;
use PHPUnit\Framework\Attributes\Group;

/**
 * The writes of a task list and of its items take their tag (API-26, QUE-2, QUE-3), the clock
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
