<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use App\Enums\WorkingTable;
use App\Models\Permissions\Role;
use App\Models\Permissions\RoleGrant;
use App\Models\Permissions\RoleNeededCertification;
use App\Models\Permissions\RolePermission;
use App\Models\Tasks\TaskListRole;
use App\Services\Audit\MigrationWindow;
use App\Services\Audit\WorkingStore;
use App\Services\Permissions\RoleGrantReader;
use App\Services\Permissions\StartingRoleSeeder;
use App\Support\Permissions\RoleDefinition;
use App\Support\Permissions\StartingRoles;
use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Database\Events\NoPendingMigrations;
use Illuminate\Support\Facades\DB;

/**
 * The starting roles (docs/design.md PRM-3, D175, R59): made once every migration of an install has run,
 * from the migrations or from a base file, as ordinary roles through the part's service, audited as the
 * system's doing, and never made twice. A system installed before the Instructor and Shop steward roles
 * were left out has them retired where nobody holds them.
 */
final class StartingRolesSeedTest extends PermissionsTestCase
{
    public function test_install_made_every_starting_role_as_it_is_defined(): void
    {
        $holdings = $this->app->make(RoleGrantReader::class);
        foreach (StartingRoles::all() as $definition) {
            $role = $this->stored(Role::class)->where('name', $definition->name)->orderBy('id')->first();
            $this->assertInstanceOf(Role::class, $role, $definition->name);
            $this->assertEqualsCanonicalizing($definition->permissions, $holdings->listPermissionsByRole([$role])[$role->id] ?? [], $definition->name);
        }
    }

    public function test_the_starting_roles_were_written_through_the_audit_path_by_the_system(): void
    {
        $first = $this->stored(Role::class)->where('name', StartingRoles::SYSTEM_ADMIN)->orderBy('id')->firstOrFail();

        $entry = DB::table('audit_entries')->where('record_type', 'role')->where('record_public_id', $first->public_id)->where('action', 'created')->first();

        $this->assertNotNull($entry);
        $this->assertSame('system', $entry->actor_type);
        $this->assertSame(StartingRoleSeeder::CAUSE, $entry->cause);
    }

    public function test_seeding_again_makes_nothing(): void
    {
        $roles = DB::table('roles')->count();
        $held = DB::table('role_permissions')->count();

        $this->assertSame(0, $this->app->make(StartingRoleSeeder::class)->seed());

        $this->assertSame($roles, DB::table('roles')->count());
        $this->assertSame($held, DB::table('role_permissions')->count());
    }

    public function test_a_system_with_no_role_has_the_starting_roles_once_a_run_of_migrations_ends(): void
    {
        DB::beginTransaction();
        try {
            // A role an item includes units with, which a span kept as written may name, is let go of for the
            // length of the test, which is rolled back.
            $this->app->make(MigrationWindow::class)->during(static function (): void {
                DB::statement('ALTER TABLE item_included_units DROP CONSTRAINT item_included_units_role_id_foreign');
            });
            $this->asSomeone(function (): void {
                $store = $this->app->make(WorkingStore::class);
                $store->statement(WorkingTable::RoleGrantUses, 'DELETE FROM role_grant_uses');
                $store->statement(WorkingTable::RoleEndAnnouncements, 'DELETE FROM role_end_announcements');
                foreach ($this->stored(RoleGrant::class)->get() as $grant) {
                    $grant->delete();
                }
                foreach ($this->stored(RolePermission::class)->get() as $held) {
                    $held->delete();
                }
                foreach ($this->stored(RoleNeededCertification::class)->get() as $need) {
                    $need->delete();
                }
                foreach ($this->stored(TaskListRole::class)->get() as $given) {
                    $given->delete();
                }
                foreach ($this->stored(Role::class)->get() as $role) {
                    $role->delete();
                }
            });
            $this->assertSame(0, DB::table('roles')->count());

            event(new MigrationsEnded('up', ['pretend' => true]));
            event(new MigrationsEnded('down'));
            $this->assertSame(0, DB::table('roles')->count(), 'A run only shown, or one that goes down, makes nothing.');

            event(new NoPendingMigrations('up'));
            $this->assertSame(array_map(static fn (RoleDefinition $role): string => $role->name, StartingRoles::all()), DB::table('roles')->orderBy('id')->pluck('name')->all(), 'A base file loaded with nothing left to run.');
            $this->assertNotContains('Instructor', DB::table('roles')->pluck('name')->all());

            event(new MigrationsEnded('up'));
            $this->assertSame(count(StartingRoles::all()), DB::table('roles')->count(), 'Made once.');
        } finally {
            DB::rollBack();
        }
    }
}
