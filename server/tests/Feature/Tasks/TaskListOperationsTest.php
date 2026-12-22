<?php

declare(strict_types=1);

namespace Tests\Feature\Tasks;

use App\Enums\Catalogue\TaskListKey;
use App\Support\Tasks\TaskListDeclaration;
use App\Support\Tasks\TaskListDeclarations;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;

/**
 * The operations listTaskLists, readTaskList and changeTaskList (docs/design.md QUE-1, QUE-3, QUE-4, D155): a
 * person's home lists the task lists given to a role they hold, with a count on each; which roles work a
 * task list is data on the task list, so changing them changes who sees it; and a task list posts where it is set
 * to, to transports that post to a destination.
 */
final class TaskListOperationsTest extends TasksTestCase
{
    public function test_a_person_sees_the_task_lists_given_to_a_role_they_hold_and_changing_the_roles_changes_who_sees_them(): void
    {
        $manager = $this->manager();
        $first = $this->worker();
        $second = $this->worker();
        $this->minorWithoutGuardian();
        $this->giveTaskList(TaskListKey::GuardianMissing, [$first['role']], $manager['headers']);
        $this->giveTaskList(TaskListKey::GoneQuiet, [$first['role'], $second['role']], $manager['headers']);

        $firstSees = $this->callOperation('GET', '/api/v1/taskLists', headers: $first['headers']);
        $secondSees = $this->callOperation('GET', '/api/v1/taskLists', headers: $second['headers']);

        $firstSees->assertStatus(200);
        $this->assertRespondsAsDeclared($firstSees);
        $this->assertSame('no-store', $firstSees->headers->get('Cache-Control'));
        $this->assertSame(['guardianMissing', 'goneQuiet'], array_column((array) $firstSees->json('items'), 'key'));
        $this->assertGreaterThanOrEqual(1, $firstSees->json('items.0.count'));
        $this->assertSame(['key', 'etag', 'count', 'oldestSince', 'resolvable', 'yours'], array_keys((array) $firstSees->json('items.0')), 'A worker\'s list carries neither the task list\'s roles nor where it posts.');
        $this->assertSame(['goneQuiet'], array_column((array) $secondSees->json('items'), 'key'));
        $this->callOperation('GET', '/api/v1/taskLists/guardianMissing/tasks', headers: $second['headers'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');

        $this->giveTaskList(TaskListKey::GuardianMissing, [$second['role']], $manager['headers']);

        $this->assertSame(['goneQuiet'], array_column((array) $this->callOperation('GET', '/api/v1/taskLists', headers: $first['headers'])->json('items'), 'key'));
        $this->assertSame(['guardianMissing', 'goneQuiet'], array_column((array) $this->callOperation('GET', '/api/v1/taskLists', headers: $second['headers'])->json('items'), 'key'));
        $this->callOperation('GET', '/api/v1/taskLists/guardianMissing/tasks?limit=1', headers: $second['headers'])->assertStatus(200);
        $this->callOperation('GET', '/api/v1/taskLists/guardianMissing/tasks?limit=1', headers: $first['headers'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
    }

    public function test_the_list_pages_by_cursor_and_refuses_a_cursor_it_did_not_give(): void
    {
        $manager = $this->manager();
        $worker = $this->signedIn();
        $declared = $this->declaredKeys();
        $this->assertGreaterThan(3, count($declared));
        foreach ($declared as $taskList) {
            $this->giveTaskList($taskList, [$worker['role']], $manager['headers']);
        }

        $first = $this->callOperation('GET', '/api/v1/taskLists?limit=3', headers: $worker['headers']);
        $rest = $this->callOperation('GET', '/api/v1/taskLists?limit=200&cursor='.urlencode((string) $first->json('nextCursor')), headers: $worker['headers']);

        $values = array_map(static fn (TaskListKey $taskList): string => $taskList->value, $declared);
        $this->assertSame(array_slice($values, 0, 3), array_column((array) $first->json('items'), 'key'));
        $rest->assertStatus(200);
        $this->assertSame(array_slice($values, 3), array_column((array) $rest->json('items'), 'key'));
        $this->assertNull($rest->json('nextCursor'));
        $this->callOperation('GET', '/api/v1/taskLists?cursor=notOneOfOurs', headers: $worker['headers'])->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
    }

    public function test_a_worker_given_every_task_list_is_answered_no_leaving_task_list(): void
    {
        $manager = $this->manager();
        $worker = $this->signedIn();
        foreach ($this->declaredKeys() as $taskList) {
            $this->giveTaskList($taskList, [$worker['role']], $manager['headers']);
        }

        $listed = $this->callOperation('GET', '/api/v1/taskLists?limit=200', headers: $worker['headers']);

        $listed->assertStatus(200);
        $this->assertNull($listed->json('nextCursor'));
        $this->assertNotContains('leaving', array_column((array) $listed->json('items'), 'key'));
    }

    public function test_the_next_page_goes_on_from_the_cursor_s_task_list_when_the_caller_no_longer_reaches_it(): void
    {
        $manager = $this->manager();
        $worker = $this->signedIn();
        $declared = $this->declaredKeys();
        $this->assertGreaterThan(3, count($declared));
        foreach ($declared as $taskList) {
            $this->giveTaskList($taskList, [$worker['role']], $manager['headers']);
        }
        $first = $this->callOperation('GET', '/api/v1/taskLists?limit=2', headers: $worker['headers']);
        $this->assertSame([$declared[0]->value, $declared[1]->value], array_column((array) $first->json('items'), 'key'));
        $this->assertIsString($first->json('nextCursor'));

        $this->giveTaskList($declared[1], [], $manager['headers']);
        $rest = $this->callOperation('GET', '/api/v1/taskLists?limit=2&cursor='.urlencode((string) $first->json('nextCursor')), headers: $worker['headers']);

        $rest->assertStatus(200);
        $this->assertSame([$declared[2]->value, $declared[3]->value], array_column((array) $rest->json('items'), 'key'));
    }

    public function test_a_task_list_is_read_and_changed_by_a_manager_and_every_change_is_audited(): void
    {
        $manager = $this->manager();
        $worker = $this->signedIn();
        $transport = $this->transport();
        $before = DB::table('audit_entries')->whereIn('record_table', ['task_lists', 'task_list_roles', 'task_list_destinations'])->count();

        $changed = $this->callOperationFromRead('PATCH', '/api/v1/taskLists/goneQuiet', [
            'roleIds' => [$worker['role']->public_id],
            'posting' => ['mode' => 'dailySummary', 'destinations' => [['pluginId' => $transport->id->value, 'destination' => 'placeholderChannel']]],
        ], $manager['headers']);
        $read = $this->callOperation('GET', '/api/v1/taskLists/goneQuiet', headers: $manager['headers']);

        $changed->assertStatus(200);
        $this->assertRespondsAsDeclared($changed);
        $this->assertSame('no-store', $changed->headers->get('Cache-Control'));
        $read->assertStatus(200);
        $this->assertRespondsAsDeclared($read);
        $this->assertSame('no-store', $read->headers->get('Cache-Control'));
        $this->assertSame($changed->json(), $read->json());
        $this->assertSame([$worker['role']->public_id], $read->json('roleIds'));
        $this->assertSame(['mode' => 'dailySummary', 'destinations' => [['pluginId' => $transport->id->value, 'destination' => 'placeholderChannel']]], ApiTestCase::withoutTags($read->json('posting')));
        $this->assertGreaterThan($before, DB::table('audit_entries')->whereIn('record_table', ['task_lists', 'task_list_roles', 'task_list_destinations'])->count());

        $afterRoles = $this->callOperationFromRead('PATCH', '/api/v1/taskLists/goneQuiet', ['posting' => ['mode' => 'none', 'destinations' => []]], $manager['headers']);
        $this->assertSame([$worker['role']->public_id], $afterRoles->json('roleIds'), 'What is not sent is left as it was.');
        $this->assertSame(['mode' => 'none', 'destinations' => []], ApiTestCase::withoutTags($afterRoles->json('posting')));
    }

    public function test_a_change_naming_a_role_or_a_transport_that_is_not_there_is_refused_and_changes_nothing(): void
    {
        $manager = $this->manager();
        $worker = $this->signedIn();
        $this->giveTaskList(TaskListKey::Unreachable, [$worker['role']], $manager['headers']);
        $emailOnly = $this->transport(['carriesEmail']);

        $this->callOperationFromRead('PATCH', '/api/v1/taskLists/unreachable', ['roleIds' => [$this->ids->next()->value]], $manager['headers'])
            ->assertStatus(422)->assertJsonPath('error.code', 'unknownReference')->assertJsonStructure(['error' => ['fields' => ['roleIds.0']]]);
        $this->callOperationFromRead('PATCH', '/api/v1/taskLists/unreachable', ['posting' => ['mode' => 'dailySummary', 'destinations' => [['pluginId' => $emailOnly->id->value, 'destination' => 'placeholderChannel']]]], $manager['headers'])
            ->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->callOperationFromRead('PATCH', '/api/v1/taskLists/unreachable', ['roleIds' => [$this->ids->next()->value.'x']], $manager['headers'])
            ->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => ['roleIds.0']]]);
        $this->callOperationFromRead('PATCH', '/api/v1/taskLists/unreachable', ['posting' => ['mode' => 'dailySummary', 'destinations' => [['pluginId' => $emailOnly->id->value.'x', 'destination' => 'placeholderChannel']]]], $manager['headers'])
            ->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => ['posting.destinations.0.pluginId']]]);
        $this->callOperationFromRead('PATCH', '/api/v1/taskLists/unreachable', [], $manager['headers'])->assertStatus(400);
        $this->callOperationFromRead('PATCH', '/api/v1/taskLists/unreachable', ['roleIds' => [], 'colour' => 'red'], $manager['headers'])
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['colour']]]);

        $read = $this->callOperation('GET', '/api/v1/taskLists/unreachable', headers: $manager['headers']);
        $this->assertSame([$worker['role']->public_id], $read->json('roleIds'));
        $this->assertSame('none', $read->json('posting.mode'));
    }

    /**
     * The task lists the parts declare, in the catalogue's order: the ones a list can hold.
     *
     * @return list<TaskListKey>
     */
    private function declaredKeys(): array
    {
        return array_map(static fn (TaskListDeclaration $declaration): TaskListKey => $declaration->key, $this->app->make(TaskListDeclarations::class)->all());
    }
}
