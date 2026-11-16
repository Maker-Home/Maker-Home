<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Enums\WorkingTable;
use App\Models\Permissions\Role;
use App\Models\Permissions\RoleGrant;
use App\Models\Permissions\RolePermissionApart;
use App\Models\Queues\QueueRole;
use App\Services\Audit\WorkingStore;
use App\Services\Permissions\RoleHoldings;
use App\Services\Permissions\RoleService;
use App\Services\Permissions\StartingRoleSeeder;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\RoleDefinition;
use App\Support\Permissions\StartingRoles;
use App\Support\Refusal;
use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Database\Events\NoPendingMigrations;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;
use Tests\Support\MemoryLogger;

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
        $holdings = $this->app->make(RoleHoldings::class);
        foreach (StartingRoles::all() as $definition) {
            $role = $this->stored(Role::class)->where('name', $definition->name)->orderBy('id')->first();
            $this->assertInstanceOf(Role::class, $role, $definition->name);
            $this->assertEquals($definition->levels, $role->levels(), $definition->name);
            $this->assertSame($definition->gives(), $holdings->gives($role), $definition->name);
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
        $apart = DB::table('role_permissions_apart')->count();

        $this->assertSame(0, $this->app->make(StartingRoleSeeder::class)->seed());

        $this->assertSame($roles, DB::table('roles')->count());
        $this->assertSame($apart, DB::table('role_permissions_apart')->count());
    }

    public function test_a_system_with_no_role_has_the_starting_roles_once_a_run_of_migrations_ends(): void
    {
        DB::beginTransaction();
        try {
            $this->asSomeone(function (): void {
                $store = $this->app->make(WorkingStore::class);
                $store->statement(WorkingTable::RoleGrantUses, 'DELETE FROM role_grant_uses');
                $store->statement(WorkingTable::RoleEndAnnouncements, 'DELETE FROM role_end_announcements');
                foreach ($this->stored(RoleGrant::class)->get() as $grant) {
                    $grant->delete();
                }
                foreach ($this->stored(RolePermissionApart::class)->get() as $apart) {
                    $apart->delete();
                }
                foreach ($this->stored(QueueRole::class)->get() as $given) {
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

    public function test_the_migration_that_brings_an_installed_system_up_to_date_retires_the_unlimited_roles_nobody_holds(): void
    {
        $log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $log);
        $roles = $this->app->make(RoleService::class);
        $holdings = $this->app->make(RoleHoldings::class);
        DB::beginTransaction();
        try {
            $instructor = $this->asSomeone(fn (): Role => $roles->create(self::asInstalled('Instructor', ['view', 'none', 'work', 'work', 'none', 'work', 'none', 'none'])));
            $steward = $this->asSomeone(fn (): Role => $roles->create(self::asInstalled('Shop steward', ['view', 'none', 'view', 'manage', 'manage', 'work', 'view', 'none'])));
            $changedSince = $this->asSomeone(fn (): Role => $roles->create(self::asInstalled('Instructor', ['view', 'none', 'work', 'view', 'none', 'work', 'none', 'none'])));
            $this->give($this->person(), $steward);
            $admin = $roles->firstCarrying(Permission::SystemGlobalAdmin);
            $this->assertInstanceOf(Role::class, $admin);
            $without = array_values(array_filter($holdings->apartOf([$admin])[$admin->id], static fn (Permission $permission): bool => $permission !== Permission::SystemCallerAddressState));
            $this->assertInstanceOf(Role::class, $this->asSomeone(fn (): Role|Refusal => $roles->change($admin, null, null, $without, null)));

            (require database_path('migrations/2026_11_13_001204_update_starting_roles.php'))->up();

            $this->assertNotNull($instructor->fresh()?->retired_at, 'Nobody held it.');
            $this->assertNull($steward->fresh()?->retired_at, 'Somebody holds it.');
            $this->assertTrue($log->has('warning', 'A starting role with no limit is still held, so it was not retired'));
            $this->assertNull($changedSince->fresh()?->retired_at, 'A role an admin has changed is left alone.');
            $this->assertContains(Permission::SystemCallerAddressState, $holdings->apartOf([$admin])[$admin->id]);
        } finally {
            DB::rollBack();
        }
    }

    /**
     * A role as an install before the limit was made it: a name and its levels, in the order of the areas.
     *
     * @param  string  $name  The name.
     * @param  list<string>  $levels  The levels.
     */
    private static function asInstalled(string $name, array $levels): RoleDefinition
    {
        $all = [];
        foreach (array_keys(AreaLevels::everywhere(Level::None)->all()) as $index => $area) {
            $all[$area] = Level::from($levels[$index]);
        }

        return new RoleDefinition($name, new AreaLevels($all), []);
    }
}
