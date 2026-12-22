<?php

declare(strict_types=1);

namespace Tests\Feature\Tasks;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TaskListKey;
use App\Support\Tasks\TaskListDeclaration;
use App\Support\Tasks\TaskListDeclarations;

/**
 * The list of task lists carries each task list's settings to a caller who may read them (docs/design.md QUE-3,
 * QUE-4): the roles it is given to and where it posts, as readTaskList gives them, so a page of every task list's
 * settings reads the list once; and such a caller is given every task list, those of their roles marked as theirs, while
 * a worker who may not read the settings is given their own alone.
 */
final class TaskListRowSettingsTest extends TasksTestCase
{
    public function test_a_row_carries_the_roles_and_the_posting_to_a_caller_who_reads_the_settings_and_a_worker_is_given_neither(): void
    {
        $manager = $this->manager();
        $worker = $this->worker();
        $this->giveTaskList(TaskListKey::GoneQuiet, [$manager['role'], $worker['role']], $manager['headers']);

        $managed = array_column((array) $this->callOperation('GET', '/api/v1/taskLists', headers: $manager['headers'])->assertStatus(200)->json('items'), null, 'key');
        $read = $this->callOperation('GET', '/api/v1/taskLists/goneQuiet', headers: $manager['headers'])->assertStatus(200);
        $worked = $this->callOperation('GET', '/api/v1/taskLists', headers: $worker['headers'])->assertStatus(200);

        $this->assertSame([$read->json('roleIds'), $read->json('posting')], [$managed['goneQuiet']['roleIds'] ?? null, $managed['goneQuiet']['posting'] ?? null], 'The row carries the settings as the read gives them.');
        $this->assertSame(['key', 'etag', 'count', 'oldestSince', 'resolvable', 'yours'], array_keys((array) $worked->json('items.0')), 'A worker who may not read the settings is given neither.');
    }

    public function test_a_caller_who_reads_the_settings_is_given_every_task_list_and_those_of_their_roles_marked_theirs(): void
    {
        $manager = $this->manager();
        $reader = $this->signedIn([Permission::SystemTaskListView]);
        $this->giveTaskList(TaskListKey::GoneQuiet, [$reader['role']], $manager['headers']);
        $declared = array_map(static fn (TaskListDeclaration $declaration): string => $declaration->key->value, $this->app->make(TaskListDeclarations::class)->all());

        $rows = (array) $this->callOperation('GET', '/api/v1/taskLists?limit=200', headers: $reader['headers'])->assertStatus(200)->json('items');

        $this->assertEqualsCanonicalizing($declared, array_column($rows, 'key'), 'Every task list, the ones they work and the ones they do not.');
        $this->assertSame(['goneQuiet'], array_keys(array_filter(array_column($rows, 'yours', 'key'))), 'Only the one given to their role is theirs.');
        foreach ($rows as $row) {
            $this->assertIsArray($row);
            $this->assertArrayHasKey('roleIds', $row, 'Each carries its settings.');
            $this->assertArrayHasKey('posting', $row);
        }
    }
}
