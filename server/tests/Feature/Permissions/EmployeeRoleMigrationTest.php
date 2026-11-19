<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use App\Models\Permissions\Role;
use App\Services\Permissions\RoleHoldings;
use App\Services\Permissions\RoleService;
use App\Support\ActedBy;
use App\Support\Permissions\RoleDefinition;
use App\Support\Permissions\StartingRoles;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;

/**
 * The migration that names the starting role of the desk Employee (docs/design.md PRM-3, D242): found by
 * its starting key, it is renamed where it still has its old name, through the roles' service and audited
 * as the system's doing, with its levels as they were; a role an admin renamed keeps the admin's name; and
 * running it again changes nothing. A fresh install makes the role as Employee. The starting role is the
 * run's own, so each case gives it back as it was.
 */
final class EmployeeRoleMigrationTest extends PermissionsTestCase
{
    /** The migration, by its file. */
    private const string MIGRATION = 'migrations/2026_11_15_610102_name_the_starting_role_of_the_desk_employee.php';

    public function test_a_fresh_install_makes_the_role_as_employee_with_the_levels_of_the_desk(): void
    {
        $role = $this->startingRole();

        $this->assertSame('Employee', $role->name);
        $this->assertCount(1, array_filter(StartingRoles::all(), static fn (RoleDefinition $definition): bool => $definition->name === 'Employee'));
        $this->assertSame([], array_filter(StartingRoles::all(), static fn (RoleDefinition $definition): bool => $definition->name === 'Front desk'));
    }

    public function test_the_role_under_its_old_name_is_renamed_and_its_levels_stay(): void
    {
        $role = $this->startingRole();
        $asMade = $role->name;
        try {
            $this->rename($role, 'Front desk');
            $levels = $this->levelsOf($role);
            $last = (int) DB::table('audit_entries')->max('id');

            (require database_path(self::MIGRATION))->up();

            $this->assertSame('Employee', $this->reread($role)->name);
            $this->assertSame($levels, $this->levelsOf($role), 'Its levels are as they were.');
            $entries = DB::table('audit_entries')->where('id', '>', $last)->get(['actor_type', 'cause']);
            $this->assertNotEmpty($entries, 'The change is on the audit path.');
            foreach ($entries as $entry) {
                $this->assertSame(['system', 'install:startingRoles'], [$entry->actor_type, $entry->cause]);
            }

            $last = (int) DB::table('audit_entries')->max('id');
            (require database_path(self::MIGRATION))->up();
            $this->assertSame(0, DB::table('audit_entries')->where('id', '>', $last)->count(), 'Run again, it changes nothing.');
        } finally {
            $this->rename($role, $asMade);
        }
    }

    public function test_a_role_an_admin_renamed_keeps_the_admins_name(): void
    {
        $role = $this->startingRole();
        $asMade = $role->name;
        try {
            $this->rename($role, 'Desk team');

            (require database_path(self::MIGRATION))->up();

            $this->assertSame('Desk team', $this->reread($role)->name);
        } finally {
            $this->rename($role, $asMade);
        }
    }

    /**
     * The starting role of the desk, by its starting key.
     */
    private function startingRole(): Role
    {
        $role = $this->app->make(RoleHoldings::class)->inUse()->where('starting_key', StartingRoles::keyOf('Employee'))->orderBy('id')->first();
        $this->assertInstanceOf(Role::class, $role);

        return $role;
    }

    /**
     * The role as stored now.
     *
     * @param  Role  $role  The role.
     */
    private function reread(Role $role): Role
    {
        return $this->app->make(RoleHoldings::class)->inUse()->whereKey($role->id)->firstOrFail();
    }

    /**
     * The role's levels as stored now, area by area.
     *
     * @param  Role  $role  The role.
     * @return array<string, mixed>
     */
    private function levelsOf(Role $role): array
    {
        return array_diff_key($this->reread($role)->getAttributes(), array_flip(['name', 'updated_at']));
    }

    /**
     * Rename a role, as an admin would.
     *
     * @param  Role  $role  The role.
     * @param  string  $name  Its new name.
     */
    private function rename(Role $role, string $name): void
    {
        $this->assertInstanceOf(Role::class, $this->asSomeone(fn (): Role|Refusal => $this->app->make(RoleService::class)->change($role, $name, null, null, ActedBy::system())));
    }
}
