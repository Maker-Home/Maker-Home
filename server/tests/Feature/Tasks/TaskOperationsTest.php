<?php

declare(strict_types=1);

namespace Tests\Feature\Tasks;

use App\Contracts\People\PersonMerger;
use App\Contracts\People\SuspensionRepository;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TaskListKey;
use App\Enums\System\LogLevel;
use App\Models\People\Person;
use App\Models\People\Suspension;
use App\Models\Permissions\RoleGrant;
use App\Services\Permissions\RoleGrantService;
use App\Services\System\StoredLog;
use App\Support\ActedBy;
use App\Support\System\LogLine;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\ApiTestCase;

/**
 * The operations listTasks, setTaskAssignee, clearTaskAssignee, resolveTask and
 * addTaskNote (docs/design.md QUE-2, P6): an item is in a task list because of a fact and leaves when the
 * fact changes, with nothing written by the task lists part; an item is assigned to a person who works the
 * task list so that nobody else works it, and the assignment falls away when the item leaves or the assignee
 * can no longer work the task list; notes stay with the record the item is about; only the task lists whose items
 * have no fact that changes take a resolution. An item, like its task list, is reached only through a role the
 * task list is given to.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class TaskOperationsTest extends TasksTestCase
{
    public function test_an_item_appears_because_of_its_fact_and_leaves_when_the_fact_changes_with_nothing_written_by_the_task_lists(): void
    {
        $manager = $this->manager();
        $worker = $this->worker();
        $this->giveTaskList(TaskListKey::GuardianMissing, [$worker['role']], $manager['headers']);
        $grownUp = $this->people->person(30);
        $before = $this->ownRows();

        $minor = $this->minorWithoutGuardian();
        $withMinor = $this->itemsOf(TaskListKey::GuardianMissing, $worker['headers']);
        $this->addGuardian($minor);
        $withGuardian = $this->itemsOf(TaskListKey::GuardianMissing, $worker['headers']);

        $this->assertArrayHasKey($minor->public_id, $withMinor);
        $this->assertArrayNotHasKey($grownUp->public_id, $withMinor);
        $item = $withMinor[$minor->public_id];
        $this->assertSame('guardianMissing', $item['taskListKey']);
        $this->assertSame(['type' => 'person', 'id' => $minor->public_id], ApiTestCase::withoutTags($item['record']));
        $this->assertSame(['id' => $minor->public_id, 'name' => $minor->display_name], ApiTestCase::withoutTags($item['person']), 'An item that is given names its person.');
        $this->assertNull($item['assignee']);
        $this->assertNull($item['title'], 'A task list that leaves by fact gives no title.');
        $this->assertNull($item['count']);
        $this->assertSame([], $item['notes']);
        $this->assertArrayNotHasKey($minor->public_id, $withGuardian);
        $this->assertSame($before, $this->ownRows(), 'Nothing of the task lists was written for the item to come or go.');
    }

    public function test_an_item_about_a_person_is_given_only_to_a_caller_who_may_see_all_it_tells_of_them(): void
    {
        $manager = $this->manager();
        $worker = $this->worker();
        $namesOnly = $this->signedIn([Permission::MembersPersonListView]);
        $noMembers = $this->signedIn();
        $this->giveTaskList(TaskListKey::GuardianMissing, [$worker['role'], $namesOnly['role'], $noMembers['role']], $manager['headers']);
        $minor = $this->minorWithoutGuardian(15);
        $item = '/api/v1/taskLists/guardianMissing/tasks/'.$minor->public_id;

        $seen = $this->itemsOf(TaskListKey::GuardianMissing, $worker['headers']);
        $count = fn (array $as): mixed => array_column((array) $this->callOperation('GET', '/api/v1/taskLists', headers: $as)->json('items'), 'count', 'key')['guardianMissing'] ?? null;

        $this->assertSame($minor->public_id, $seen[$minor->public_id]['person']['id'] ?? null);
        $this->assertGreaterThanOrEqual(1, $count($worker['headers']));
        $this->assertSame([], $this->itemsOf(TaskListKey::GuardianMissing, $namesOnly['headers']), 'Who lists people and does not view them, and so does not see ages, is given no item that tells an age.');
        $this->assertSame(0, $count($namesOnly['headers']), 'Nor counts one.');
        $this->assertSame([], $this->itemsOf(TaskListKey::GuardianMissing, $noMembers['headers']));
        $this->assertSame(0, $count($noMembers['headers']));
        foreach ([$namesOnly, $noMembers] as $caller) {
            $this->callOperationFromRead('PUT', $item.'/assignee', ['personId' => $caller['person']->public_id], $caller['headers'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
            $this->callOperationFromRead('DELETE', $item.'/assignee', headers: $caller['headers'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
            $this->callOperationFromRead('POST', $item.'/resolve', headers: $caller['headers'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
            $this->callOperation('POST', $item.'/notes', ['text' => 'Called the family.'], $caller['headers'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
            $this->callOperation('POST', $item.'/notes', [], $caller['headers'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
            $this->callOperationFromRead('DELETE', $item.'/assignee?unasked=1', headers: $caller['headers'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        }
    }

    public function test_the_items_of_a_task_list_the_caller_holds_no_role_of_are_refused(): void
    {
        $manager = $this->manager();
        $worker = $this->worker();
        $outsider = $this->worker();
        $this->giveTaskList(TaskListKey::GuardianMissing, [$worker['role']], $manager['headers']);
        $this->giveTaskList(TaskListKey::Unreachable, [$outsider['role']], $manager['headers']);
        $minor = $this->minorWithoutGuardian();
        $item = '/api/v1/taskLists/guardianMissing/tasks/'.$minor->public_id;

        $notTheirs = $this->callOperation('GET', '/api/v1/taskLists/guardianMissing/tasks', headers: $outsider['headers']);
        $undeclared = $this->callOperation('GET', '/api/v1/taskLists/notAList/tasks', headers: $outsider['headers']);

        $notTheirs->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $undeclared->assertStatus(403);
        $this->assertSame(array_diff_key((array) $undeclared->json('error'), ['requestId' => true]), array_diff_key((array) $notTheirs->json('error'), ['requestId' => true]), 'A task list not theirs is refused exactly as a task list that does not exist.');
        $this->callOperationFromRead('PUT', $item.'/assignee', ['personId' => $outsider['person']->public_id], $outsider['headers'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperationFromRead('DELETE', $item.'/assignee', headers: $outsider['headers'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('POST', $item.'/notes', ['text' => 'Called the family.'], $outsider['headers'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperationFromRead('DELETE', '/api/v1/taskLists/unreachable/tasks/'.$minor->public_id.'/assignee', headers: $outsider['headers'])
            ->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperationFromRead('DELETE', '/api/v1/taskLists/guardianMissing/tasks/'.$this->ids->next()->value.'/assignee', headers: $worker['headers'])->assertStatus(404);
        $this->callOperationFromRead('DELETE', '/api/v1/taskLists/guardianMissing/tasks/notAnId/assignee', headers: $worker['headers'])->assertStatus(404);
    }

    public function test_setting_an_assignee_marks_the_item_and_the_list_shows_the_assignee_and_since_when(): void
    {
        $manager = $this->manager();
        $first = $this->worker();
        $second = $this->worker();
        $this->giveTaskList(TaskListKey::GuardianMissing, [$first['role'], $second['role']], $manager['headers']);
        $this->travelTo(CarbonImmutable::now()->startOfSecond());
        $minor = $this->minorWithoutGuardian();
        $item = '/api/v1/taskLists/guardianMissing/tasks/'.$minor->public_id;

        $mine = $this->callOperationFromRead('PUT', $item.'/assignee', ['personId' => $first['person']->public_id], $first['headers']);
        $this->travel(1)->minutes();
        $again = $this->callOperationFromRead('PUT', $item.'/assignee', ['personId' => $first['person']->public_id], $first['headers']);
        $toAnother = $this->callOperationFromRead('PUT', $item.'/assignee', ['personId' => $first['person']->public_id], $second['headers']);
        $seenByOther = $this->itemsOf(TaskListKey::GuardianMissing, $second['headers'])[$minor->public_id];
        $reassigned = $this->callOperationFromRead('PUT', $item.'/assignee', ['personId' => $second['person']->public_id], $first['headers']);

        $mine->assertStatus(200);
        $this->assertRespondsAsDeclared($mine);
        $this->assertSame('no-store', $mine->headers->get('Cache-Control'));
        $this->assertSame([$first['person']->public_id, $first['person']->display_name], [$mine->json('assignee.id'), $mine->json('assignee.name')]);
        $this->assertNotNull($mine->json('assignedAt'));
        $this->assertSame($mine->json('assignedAt'), $again->assertStatus(200)->json('assignedAt'), 'Sent twice it is the same as once.');
        $toAnother->assertStatus(200);
        $this->assertSame([$first['person']->public_id, $mine->json('assignedAt')], [$seenByOther['assignee']['id'] ?? null, $seenByOther['assignedAt']], 'Another worker sees whom it is assigned to, and since when.');
        $this->assertSame($second['person']->public_id, $reassigned->assertStatus(200)->json('assignee.id'), 'Anyone who works the task list assigns it to another who does.');
    }

    public function test_clearing_the_assignee_leaves_the_item_unassigned_by_anyone_who_works_the_task_list(): void
    {
        $manager = $this->manager();
        $first = $this->worker();
        $second = $this->worker();
        $this->giveTaskList(TaskListKey::GuardianMissing, [$first['role'], $second['role']], $manager['headers']);
        $minor = $this->minorWithoutGuardian();
        $item = '/api/v1/taskLists/guardianMissing/tasks/'.$minor->public_id;
        $this->callOperationFromRead('PUT', $item.'/assignee', ['personId' => $first['person']->public_id], $first['headers'])->assertStatus(200);

        $cleared = $this->callOperationFromRead('DELETE', $item.'/assignee', headers: $second['headers']);

        $cleared->assertStatus(200);
        $this->assertRespondsAsDeclared($cleared);
        $this->assertSame([null, null], [$cleared->json('assignee'), $cleared->json('assignedAt')]);
        $this->assertIsString($cleared->json('etag'), 'An unassignment answers the item with its new tag.');
        $this->assertNull($this->itemsOf(TaskListKey::GuardianMissing, $first['headers'])[$minor->public_id]['assignee']);
        $this->callOperationFromRead('DELETE', $item.'/assignee', headers: $first['headers'])->assertStatus(200)->assertJsonPath('assignee', null);
    }

    public function test_an_assignee_who_works_none_of_the_task_lists_roles_is_refused(): void
    {
        $manager = $this->manager();
        $worker = $this->worker();
        $elsewhere = $this->worker();
        $this->giveTaskList(TaskListKey::GuardianMissing, [$worker['role']], $manager['headers']);
        $minor = $this->minorWithoutGuardian();

        $refused = $this->callOperationFromRead('PUT', '/api/v1/taskLists/guardianMissing/tasks/'.$minor->public_id.'/assignee', ['personId' => $elsewhere['person']->public_id], $worker['headers']);

        $nobody = $this->callOperationFromRead('PUT', '/api/v1/taskLists/guardianMissing/tasks/'.$minor->public_id.'/assignee', ['personId' => $this->ids->next()->value], $worker['headers']);

        $refused->assertStatus(422)->assertJsonPath('error.code', 'personDoesNotWorkTaskList');
        $this->assertRespondsAsDeclared($refused);
        $this->assertSame(self::withoutRequestId((array) $refused->json('error')), self::withoutRequestId((array) $nobody->json('error')), 'An id of nobody is answered exactly alike.');
        $this->assertNull($this->itemsOf(TaskListKey::GuardianMissing, $worker['headers'])[$minor->public_id]['assignee']);
    }

    public function test_an_assigned_item_that_leaves_the_task_list_can_no_longer_be_assigned_or_unassigned(): void
    {
        $manager = $this->manager();
        $first = $this->worker();
        $second = $this->worker();
        $this->giveTaskList(TaskListKey::GuardianMissing, [$first['role'], $second['role']], $manager['headers']);
        $minor = $this->minorWithoutGuardian();
        $item = '/api/v1/taskLists/guardianMissing/tasks/'.$minor->public_id;
        $this->callOperationFromRead('PUT', $item.'/assignee', ['personId' => $first['person']->public_id], $first['headers'])->assertStatus(200);

        $this->addGuardian($minor);

        $this->callOperationFromRead('PUT', $item.'/assignee', ['personId' => $second['person']->public_id], $second['headers'])->assertStatus(404);
        $this->callOperationFromRead('DELETE', $item.'/assignee', headers: $first['headers'])->assertStatus(404);
        $this->callOperation('POST', '/api/v1/taskLists/guardianMissing/tasks/'.$minor->public_id.'/notes', ['text' => 'Done.'], $first['headers'])->assertStatus(404);
        $this->assertArrayNotHasKey($minor->public_id, $this->itemsOf(TaskListKey::GuardianMissing, $first['headers'], '&assigneeId='.$first['person']->public_id));
    }

    public function test_resolving_an_item_of_a_task_list_that_leaves_by_fact_is_refused(): void
    {
        $manager = $this->manager();
        $worker = $this->worker();
        $this->giveTaskList(TaskListKey::GuardianMissing, [$worker['role']], $manager['headers']);
        $minor = $this->minorWithoutGuardian();

        $refused = $this->callOperationFromRead('POST', '/api/v1/taskLists/guardianMissing/tasks/'.$minor->public_id.'/resolve', headers: $worker['headers']);

        $refused->assertStatus(422)->assertJsonPath('error.code', 'taskLeavesByFact');
        $this->assertRespondsAsDeclared($refused);
        $this->assertArrayHasKey($minor->public_id, $this->itemsOf(TaskListKey::GuardianMissing, $worker['headers']));
        $this->assertSame(0, DB::table('task_resolutions')->where('record_reference', $minor->public_id)->count());
    }

    public function test_the_assignee_filter_keeps_one_persons_items_and_none_keeps_the_unassigned(): void
    {
        $manager = $this->manager();
        $first = $this->worker();
        $second = $this->worker();
        $this->giveTaskList(TaskListKey::GuardianMissing, [$first['role'], $second['role']], $manager['headers']);
        $firsts = $this->minorWithoutGuardian();
        $seconds = $this->minorWithoutGuardian();
        $nobodys = $this->minorWithoutGuardian();
        $item = static fn (Person $minor): string => '/api/v1/taskLists/guardianMissing/tasks/'.$minor->public_id.'/assignee';
        $this->callOperationFromRead('PUT', $item($firsts), ['personId' => $first['person']->public_id], $first['headers'])->assertStatus(200);
        $this->callOperationFromRead('PUT', $item($seconds), ['personId' => $second['person']->public_id], $first['headers'])->assertStatus(200);

        $mine = array_keys($this->itemsOf(TaskListKey::GuardianMissing, $first['headers'], '&assigneeId='.$first['person']->public_id));
        $unassigned = array_keys($this->itemsOf(TaskListKey::GuardianMissing, $first['headers'], '&assigneeId=none'));

        $this->assertSame([$firsts->public_id], $mine);
        $this->assertContains($nobodys->public_id, $unassigned);
        $this->assertNotContains($firsts->public_id, $unassigned);
        $this->assertNotContains($seconds->public_id, $unassigned);
        $this->callOperation('GET', '/api/v1/taskLists/guardianMissing/tasks?assigneeId=someone', headers: $first['headers'])->assertStatus(400);
    }

    public function test_the_list_is_the_oldest_first_and_newest_first_when_sorted_by_since_descending(): void
    {
        $manager = $this->manager();
        $worker = $this->worker();
        $this->giveTaskList(TaskListKey::GuardianMissing, [$worker['role']], $manager['headers']);
        $this->minorWithoutGuardian();
        $this->travel(1)->minutes();
        $this->minorWithoutGuardian();

        $oldestFirst = array_column($this->itemsOf(TaskListKey::GuardianMissing, $worker['headers']), 'since');
        $newestFirst = array_column($this->itemsOf(TaskListKey::GuardianMissing, $worker['headers'], '&sort=-since'), 'since');

        $sorted = $oldestFirst;
        sort($sorted);
        $this->assertGreaterThanOrEqual(2, count($oldestFirst));
        $this->assertSame($sorted, $oldestFirst, 'Left out, the oldest come first.');
        $this->assertSame(array_reverse($sorted), $newestFirst);
        $this->callOperation('GET', '/api/v1/taskLists/guardianMissing/tasks?sort=name', headers: $worker['headers'])->assertStatus(400);
    }

    public function test_a_note_is_kept_on_the_item_with_its_writer(): void
    {
        $manager = $this->manager();
        $worker = $this->worker();
        $this->giveTaskList(TaskListKey::GuardianMissing, [$worker['role']], $manager['headers']);
        $minor = $this->minorWithoutGuardian();
        $notes = '/api/v1/taskLists/guardianMissing/tasks/'.$minor->public_id.'/notes';

        $first = $this->callOperation('POST', $notes, ['text' => 'Left a message for the family.'], $worker['headers']);
        $second = $this->callOperation('POST', $notes, ['text' => 'They will come in with the form.'], $worker['headers']);

        $first->assertStatus(201);
        $this->assertRespondsAsDeclared($first);
        $this->assertSame('no-store', $first->headers->get('Cache-Control'));
        $this->assertSame(['Left a message for the family.', 'They will come in with the form.'], array_column((array) $second->json('notes'), 'text'));
        $this->assertSame($worker['person']->public_id, $second->json('notes.1.by.id'));
        $this->assertSame(
            ['Left a message for the family.', 'They will come in with the form.'],
            array_column($this->itemsOf(TaskListKey::GuardianMissing, $worker['headers'])[$minor->public_id]['notes'], 'text'),
        );
        $this->callOperation('POST', $notes, ['text' => ''], $worker['headers'])->assertStatus(400);
        $this->callOperation('POST', $notes, ['text' => 'Fine.', 'pinned' => true], $worker['headers'])
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['pinned']]]);
    }

    public function test_an_assignment_falls_away_when_its_assignee_can_no_longer_work_the_task_list(): void
    {
        $manager = $this->manager();
        $first = $this->worker();
        $second = $this->worker();
        $third = $this->worker();
        $this->giveTaskList(TaskListKey::GuardianMissing, [$first['role'], $second['role'], $third['role']], $manager['headers']);
        $ended = $this->minorWithoutGuardian();
        $offTaskList = $this->minorWithoutGuardian();
        $suspended = $this->minorWithoutGuardian();
        $item = static fn (Person $minor): string => '/api/v1/taskLists/guardianMissing/tasks/'.$minor->public_id;
        $this->callOperationFromRead('PUT', $item($ended).'/assignee', ['personId' => $first['person']->public_id], $first['headers'])->assertStatus(200);
        $this->callOperationFromRead('PUT', $item($offTaskList).'/assignee', ['personId' => $second['person']->public_id], $second['headers'])->assertStatus(200);
        $this->callOperationFromRead('PUT', $item($suspended).'/assignee', ['personId' => $third['person']->public_id], $third['headers'])->assertStatus(200);

        $grant = (new RoleGrant)->newQuery()->where('person_id', $first['person']->id)->where('role_id', $first['role']->id)->firstOrFail();
        $this->assertTrue($this->app->make(RoleGrantService::class)->end($grant, ActedBy::system()));
        $this->giveTaskList(TaskListKey::GuardianMissing, [$first['role'], $third['role']], $manager['headers']);
        $this->assertInstanceOf(Suspension::class, $this->app->make(SuspensionRepository::class)->suspend($third['person'], 'Sample suspension.', ActedBy::person($manager['person'])));
        $other = $this->worker();
        $this->giveTaskList(TaskListKey::GuardianMissing, [$first['role'], $third['role'], $other['role']], $manager['headers']);
        $items = $this->itemsOf(TaskListKey::GuardianMissing, $other['headers']);

        foreach ([$ended, $offTaskList, $suspended] as $minor) {
            $this->assertNull($items[$minor->public_id]['assignee'], 'An assignment counts only while its assignee can work the task list.');
            $this->assertSame($other['person']->public_id, $this->callOperationFromRead('PUT', $item($minor).'/assignee', ['personId' => $other['person']->public_id], $other['headers'])->assertStatus(200)->json('assignee.id'));
        }
    }

    #[Group('slow')]
    public function test_a_note_s_writer_and_the_assignee_are_named_to_every_caller_who_reads_the_task_list(): void
    {
        $manager = $this->manager();
        $writer = $this->signedIn();
        $reader = $this->signedIn();
        $this->giveTaskList(TaskListKey::SystemFaults, [$writer['role'], $reader['role']], $manager['headers']);
        $message = 'A sample failure in '.self::words();
        $this->app->make(StoredLog::class)->write(new LogLine(CarbonImmutable::now()->utc()->toDateTimeImmutable(), LogLevel::Error, $message, null, null, []));
        $line = (string) DB::table('log_entries')->where('message', $message)->value('public_id');
        $id = (string) ($this->itemsOf(TaskListKey::SystemFaults, $writer['headers'])[$line]['id'] ?? '');
        $this->callOperation('POST', '/api/v1/taskLists/systemFaults/tasks/'.$id.'/notes', ['text' => 'Looking into it.'], $writer['headers'])->assertStatus(201);
        $this->callOperationFromRead('PUT', '/api/v1/taskLists/systemFaults/tasks/'.$id.'/assignee', ['personId' => $writer['person']->public_id], $writer['headers'])->assertStatus(200);

        $item = $this->itemsOf(TaskListKey::SystemFaults, $reader['headers'])[$line];

        $this->assertSame('Looking into it.', $item['notes'][0]['text'] ?? null);
        $this->assertSame([$writer['person']->public_id, $writer['person']->display_name], [$item['notes'][0]['by']['id'] ?? null, $item['notes'][0]['by']['name'] ?? null], 'A caller who may not view people is still told who wrote the note, by id and name.');
        $this->assertSame($writer['person']->public_id, $item['assignee']['id'] ?? null, 'And whom the item is assigned to.');
        $this->assertNotNull($item['assignedAt']);
    }

    public function test_a_merged_person_s_assignments_and_notes_follow_them_to_the_person_kept(): void
    {
        $manager = $this->manager();
        $merged = $this->worker();
        $kept = $this->worker();
        $this->giveTaskList(TaskListKey::GuardianMissing, [$merged['role'], $kept['role']], $manager['headers']);
        $minor = $this->minorWithoutGuardian();
        $path = '/api/v1/taskLists/guardianMissing/tasks/'.$minor->public_id;
        $this->callOperationFromRead('PUT', $path.'/assignee', ['personId' => $merged['person']->public_id], $merged['headers'])->assertStatus(200);
        $this->callOperationFromRead('POST', $path.'/notes', ['text' => 'Written before the merge.'], $merged['headers'])->assertStatus(201);

        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($kept['person'], $merged['person'], $kept['person']));
        $item = $this->itemsOf(TaskListKey::GuardianMissing, $kept['headers'])[$minor->public_id];

        $this->assertSame($kept['person']->public_id, $item['assignee']['id'] ?? null);
        $this->assertSame($kept['person']->public_id, $item['notes'][0]['by']['id'] ?? null);
        $this->assertSame(0, DB::table('task_assignments')->where('person_id', $merged['person']->id)->count());
        $this->assertSame(0, DB::table('task_notes')->where('person_id', $merged['person']->id)->count());
    }

    public function test_the_notes_and_the_assignment_on_an_item_about_a_merged_person_follow_to_the_kept_persons_item(): void
    {
        $manager = $this->manager();
        $worker = $this->worker();
        $this->giveTaskList(TaskListKey::GuardianMissing, [$worker['role']], $manager['headers']);
        $kept = $this->minorWithoutGuardian(14);
        $merged = $this->minorWithoutGuardian(14);
        $mergedItem = '/api/v1/taskLists/guardianMissing/tasks/'.$merged->public_id;
        $this->callOperationFromRead('PUT', $mergedItem.'/assignee', ['personId' => $worker['person']->public_id], $worker['headers'])->assertStatus(200);
        $this->callOperation('POST', $mergedItem.'/notes', ['text' => 'Written on the merged record.'], $worker['headers'])->assertStatus(201);

        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($kept, $merged));
        $items = $this->itemsOf(TaskListKey::GuardianMissing, $worker['headers']);

        $this->assertArrayNotHasKey($merged->public_id, $items);
        $this->assertSame('Written on the merged record.', $items[$kept->public_id]['notes'][0]['text'] ?? null);
        $this->assertSame($worker['person']->public_id, $items[$kept->public_id]['assignee']['id'] ?? null);
        $this->assertSame(0, DB::table('task_notes')->where('record_reference', $merged->public_id)->count());
        $this->assertSame(0, DB::table('task_assignments')->where('record_reference', $merged->public_id)->count());
    }

    /**
     * A refusal's error without its request's id, which differs from call to call.
     *
     * @param  array<array-key, mixed>  $error  The error, as the answer decodes it.
     * @return array<array-key, mixed>
     */
    private static function withoutRequestId(array $error): array
    {
        return array_diff_key($error, ['requestId' => true]);
    }
}
