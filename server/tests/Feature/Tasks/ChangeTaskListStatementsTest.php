<?php

declare(strict_types=1);

namespace Tests\Feature\Tasks;

use App\Enums\Catalogue\TaskListKey;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

/**
 * What a change of a task list's roles costs (docs/design.md API-1, SEC-11): each role a call names is looked up
 * once, by the step that resolves a call's ids, and the change takes the role it found from there and never
 * reads it again by its id.
 */
final class ChangeTaskListStatementsTest extends TasksTestCase
{
    public function test_each_role_named_is_looked_up_once(): void
    {
        $manager = $this->manager();
        $roles = [$this->signedIn()['role'], $this->signedIn()['role'], $this->signedIn()['role']];
        $byId = 0;
        DB::listen(static function (QueryExecuted $query) use (&$byId): void {
            if (preg_match('/from "roles" where .*"public_id" = \?/', $query->sql) === 1) {
                $byId++;
            }
        });

        $this->giveTaskList(TaskListKey::GoneQuiet, $roles, $manager['headers']);

        $this->assertSame(count($roles), $byId, 'Each role is read by its id once.');
    }
}
