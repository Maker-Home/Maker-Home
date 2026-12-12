<?php

declare(strict_types=1);

namespace Tests\Feature\Tasks;

use App\Contracts\ActorContext;
use App\Contracts\Tasks\TaskListReader;
use App\Enums\Catalogue\TaskListKey;
use App\Models\Permissions\Role;
use App\Models\Tasks\TaskList;
use App\Models\Tasks\TaskListDestination;
use App\Models\Tasks\TaskListRole;
use App\Services\Permissions\RoleService;
use App\Services\Tasks\StartingTaskListSeeder;
use App\Services\Tasks\TaskListSettings;
use App\Support\Permissions\RoleDefinition;
use App\Support\Permissions\StartingRoles;
use App\Support\Tasks\TaskListDeclaration;
use App\Support\Tasks\TaskListDeclarations;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;
use Tests\Support\FakeActorContext;
use Tests\Support\MemoryLogger;
use Tests\Support\Tasks\ListedDetails;
use Tests\TestCase;

/**
 * The starting task lists (docs/design.md QUE-3, D155): the install makes a record for every declared task list,
 * given to the starting role its part names, as the system's doing; making them again makes nothing, and
 * a task list someone changed is left as they set it.
 */
final class StartingTaskListsTest extends TestCase
{
    public function test_every_declared_task_list_has_a_record_made_at_install_and_making_them_again_makes_nothing(): void
    {
        foreach ($this->declaredKeys() as $taskList) {
            $record = DB::table('task_lists')->where('task_list_key', $taskList->value)->value('public_id');
            $this->assertIsString($record, $taskList->value);
            $this->assertTrue(DB::table('roles')->where('name', $taskList->startingRole())->exists(), "The starting role of {$taskList->value} is a starting role.");
            $this->assertSame(StartingTaskListSeeder::CAUSE, DB::table('audit_entries')->where('record_table', 'task_lists')->where('record_public_id', $record)->orderBy('sequence')->value('cause'));
        }
        $rows = DB::table('task_list_roles')->count();

        $this->assertSame(0, $this->app->make(StartingTaskListSeeder::class)->seed());
        $this->assertSame($rows, DB::table('task_list_roles')->count());
    }

    public function test_each_starting_task_list_was_given_its_starting_role_at_install(): void
    {
        $given = [];
        foreach (DB::table('audit_entries')->where('record_table', 'task_list_roles')->where('action', 'created')->where('cause', StartingTaskListSeeder::CAUSE)->pluck('changes') as $changes) {
            $fields = array_column((array) json_decode((string) $changes, true, 512, JSON_THROW_ON_ERROR), 'after', 'field');
            $given[] = [$fields['taskListId'] ?? null, $fields['roleId'] ?? null];
        }

        foreach ($this->declaredKeys() as $taskList) {
            $pair = [DB::table('task_lists')->where('task_list_key', $taskList->value)->value('public_id'), DB::table('roles')->where('starting_key', StartingRoles::keyOf($taskList->startingRole()))->value('public_id')];
            $this->assertContains($pair, $given, $taskList->value);
        }
        $this->assertCount(count($this->declaredKeys()), $given, 'Each was given its one starting role and no other.');
    }

    public function test_the_security_events_task_list_starts_posting_each_item_to_the_alert_place_and_every_other_task_list_posts_nothing(): void
    {
        foreach ($this->declaredKeys() as $taskList) {
            $record = DB::table('task_lists')->where('task_list_key', $taskList->value)->value('public_id');
            $changes = DB::table('audit_entries')->where('record_table', 'task_lists')->where('record_public_id', $record)->where('action', 'created')->value('changes');
            $fields = array_column((array) json_decode((string) $changes, true, 512, JSON_THROW_ON_ERROR), 'after', 'field');

            $this->assertSame($taskList === TaskListKey::SecurityEvents ? 'alertDestination' : 'none', $fields['postingMode'] ?? null, $taskList->value);
        }
    }

    public function test_every_starting_role_was_made_with_its_key(): void
    {
        foreach (StartingRoles::all() as $definition) {
            $this->assertSame(StartingRoles::keyOf($definition->name), DB::table('roles')->where('name', $definition->name)->orderBy('id')->value('starting_key'), $definition->name);
        }
        $this->assertSame(count(StartingRoles::all()), DB::table('roles')->whereNotNull('starting_key')->count(), 'No other role has a key.');
    }

    public function test_a_task_list_declared_later_is_given_its_starting_role_by_its_key_whatever_it_is_called_now(): void
    {
        $log = new MemoryLogger;
        $this->swap(LoggerInterface::class, $log);
        $this->app->forgetInstance(TaskListSettings::class);
        $actors = $this->app->make(ActorContext::class);
        DB::beginTransaction();
        try {
            $actors->actAs(FakeActorContext::person());
            $membership = (new Role)->newQuery()->where('starting_key', 'membership')->firstOrFail();
            $membership->name = 'Renamed membership';
            $membership->save();
            $namesake = $this->app->make(RoleService::class)->create(new RoleDefinition('Membership', []));
            $admin = (new Role)->newQuery()->where('starting_key', 'systemAdmin')->firstOrFail();
            $admin->starting_key = null;
            $admin->save();
            foreach ([TaskListKey::GuardianMissing, TaskListKey::GoneQuiet] as $taskList) {
                $record = (new TaskList)->newQuery()->where('task_list_key', $taskList->value)->firstOrFail();
                foreach ((new TaskListRole)->newQuery()->where('task_list_id', $record->id)->get() as $row) {
                    $row->delete();
                }
                foreach ((new TaskListDestination)->newQuery()->where('task_list_id', $record->id)->get() as $row) {
                    $row->delete();
                }
                $record->delete();
            }
            $actors->forget();

            $made = $this->app->make(StartingTaskListSeeder::class)->seed();

            $this->assertSame(2, $made);
            $given = fn (TaskListKey $taskList): array => DB::table('task_list_roles')->join('task_lists', 'task_lists.id', '=', 'task_list_roles.task_list_id')
                ->where('task_lists.task_list_key', $taskList->value)->pluck('task_list_roles.role_id')->all();
            $this->assertSame([$membership->id], $given(TaskListKey::GuardianMissing), 'The renamed starting role, not the role that took its name.');
            $this->assertNotContains($namesake->id, $given(TaskListKey::GuardianMissing));
            $this->assertSame([], $given(TaskListKey::GoneQuiet), 'A starting role that cannot be found gives the task list to no role.');
            $warned = array_values(array_filter($log->entries(), static fn (array $entry): bool => $entry['level'] === 'warning' && ($entry['context']['taskListKey'] ?? null) === TaskListKey::GoneQuiet->value));
            $this->assertCount(1, $warned, 'And says so in the log.');
        } finally {
            DB::rollBack();
            $actors->forget();
        }
    }

    public function test_a_task_list_of_the_catalogue_a_part_declares_later_is_made_with_its_starting_role_by_that_roles_key(): void
    {
        $declarations = $this->app->make(TaskListDeclarations::class);
        $undeclared = array_values(array_filter(TaskListKey::cases(), static fn (TaskListKey $key): bool => $declarations->find($key) === null));
        if ($undeclared === []) {
            $this->assertCount(count(TaskListKey::cases()), $declarations->all(), 'Every task list of the catalogue is declared, so none is left to declare later.');

            return;
        }
        $this->app->forgetInstance(TaskListSettings::class);
        DB::beginTransaction();
        try {
            foreach ($undeclared as $taskList) {
                $this->assertFalse(DB::table('task_lists')->where('task_list_key', $taskList->value)->exists(), $taskList->value);
                $declarations->declare(new TaskListDeclaration($taskList, 'Sample '.$taskList->value, [$taskList->startingRole()], static fn (): TaskListReader => new ListedDetails([])));
            }

            $this->assertSame(count($undeclared), $this->app->make(StartingTaskListSeeder::class)->seed());

            foreach ($undeclared as $taskList) {
                $key = StartingRoles::keyOf($taskList->startingRole());
                $this->assertNotNull($key, $taskList->value);
                $given = DB::table('task_list_roles')->join('task_lists', 'task_lists.id', '=', 'task_list_roles.task_list_id')->join('roles', 'roles.id', '=', 'task_list_roles.role_id')
                    ->where('task_lists.task_list_key', $taskList->value)->pluck('roles.starting_key')->all();
                $this->assertSame([$key], $given, $taskList->value);
            }
        } finally {
            DB::rollBack();
        }
    }

    /**
     * The task lists the parts declare, in the catalogue's order.
     *
     * @return list<TaskListKey>
     */
    private function declaredKeys(): array
    {
        return array_map(static fn (TaskListDeclaration $declaration): TaskListKey => $declaration->key, $this->app->make(TaskListDeclarations::class)->all());
    }
}
