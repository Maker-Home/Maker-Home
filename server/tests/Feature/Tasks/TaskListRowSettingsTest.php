<?php

declare(strict_types=1);

namespace Tests\Feature\Tasks;

use App\Enums\Catalogue\TaskListKey;

/**
 * The list of task lists carries each task list's settings to a caller who may read them (docs/design.md QUE-3,
 * QUE-4): the roles it is given to and where it posts, as readTaskList gives them, so a page of every task list's
 * settings reads the list once.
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
        $this->assertSame(['key', 'etag', 'count', 'oldestSince', 'resolvable'], array_keys((array) $worked->json('items.0')), 'A worker who may not read the settings is given neither.');
    }
}
