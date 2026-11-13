<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use App\Models\Permissions\Role;
use App\Services\Permissions\RoleHoldings;
use App\Services\Permissions\StartingRoleSeeder;
use App\Support\Permissions\StartingRoles;
use Illuminate\Support\Facades\DB;

/**
 * The starting roles (docs/design.md PRM-3, D175): made at install by the migration, as ordinary roles
 * through the part's service, audited as the system's doing, and never made twice.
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

        $entry = DB::table('audit_entries')->where('record_kind', 'role')->where('record_public_id', $first->public_id)->where('action', 'created')->first();

        $this->assertNotNull($entry);
        $this->assertSame('system', $entry->actor_kind);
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
}
