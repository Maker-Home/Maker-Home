<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Models\Permissions\Role;
use App\Services\Permissions\RoleHoldings;
use App\Services\Permissions\RoleService;
use App\Support\ActedBy;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\StartingRoles;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;

/**
 * The starting System admin role is stored with every area at manage (docs/design.md D295, PRM-3): a
 * fresh install makes it so, and the migration sets it on a system already installed, found by its
 * starting key whatever it is called now, through the roles' service and audited as the system's doing.
 * A role that no longer carries the global admin permission is left alone, a site whose role is gone
 * changes nothing, and running it again changes nothing. The starting role is the run's own, so each
 * case gives it back as it was.
 */
final class SystemAdminLevelsMigrationTest extends PermissionsTestCase
{
    /** The migration, by its file. */
    private const string MIGRATION = 'migrations/2026_11_16_840101_give_the_system_admin_role_every_area_at_manage.php';

    public function test_a_fresh_install_makes_the_system_admin_role_with_every_area_at_manage(): void
    {
        $this->assertSame(AreaLevels::everywhere(Level::Manage)->all(), $this->startingSystemAdmin()->levels()->all());
        $this->assertSame(AreaLevels::everywhere(Level::Manage)->all(), StartingRoles::systemAdmin()->levels->all());
    }

    public function test_an_installed_system_admin_role_is_set_to_manage_everywhere_whatever_it_is_called_now(): void
    {
        $role = $this->startingSystemAdmin();
        $asMade = [$role->name, $role->levels()];
        try {
            $this->change($role, 'Renamed by an admin', $this->asInstalled($role));
            $this->assertSame(Level::View, $this->fresh($role)->levels()->all()['money']);
            $last = (int) DB::table('audit_entries')->max('id');

            (require database_path(self::MIGRATION))->up();

            $this->assertSame(AreaLevels::everywhere(Level::Manage)->all(), $this->fresh($role)->levels()->all());
            $this->assertSame('Renamed by an admin', $this->fresh($role)->name);
            $entries = DB::table('audit_entries')->where('id', '>', $last)->get(['actor_type', 'cause']);
            $this->assertNotEmpty($entries, 'The change is on the audit path.');
            foreach ($entries as $entry) {
                $this->assertSame(['system', 'install:startingRoles'], [$entry->actor_type, $entry->cause]);
            }

            $last = (int) DB::table('audit_entries')->max('id');
            (require database_path(self::MIGRATION))->up();
            $this->assertSame(0, DB::table('audit_entries')->where('id', '>', $last)->count(), 'Run again, it changes nothing.');
        } finally {
            $this->change($role, $asMade[0], $asMade[1]);
        }
    }

    public function test_a_system_admin_role_without_the_global_admin_permission_is_left_alone(): void
    {
        DB::beginTransaction();
        try {
            $role = $this->startingSystemAdmin();
            $carried = $this->app->make(RoleHoldings::class)->apartOf([$role])[$role->id] ?? [];
            $without = array_values(array_filter($carried, static fn (Permission $permission): bool => $permission !== Permission::SystemGlobalAdmin));
            $this->give($this->person(), $this->role([], [Permission::SystemGlobalAdmin]));
            $changed = $this->asSomeone(fn (): Role|Refusal => $this->app->make(RoleService::class)->change($role, null, $this->asInstalled($role), $without, ActedBy::system()));
            $this->assertInstanceOf(Role::class, $changed);

            (require database_path(self::MIGRATION))->up();

            $this->assertSame(Level::View, $this->fresh($role)->levels()->all()['money']);
        } finally {
            DB::rollBack();
        }
    }

    public function test_a_site_whose_system_admin_role_is_gone_changes_nothing(): void
    {
        $role = $this->startingSystemAdmin();
        DB::beginTransaction();
        try {
            $this->change($role, null, $this->asInstalled($role));
            $gone = $this->fresh($role);
            $gone->starting_key = null;
            $this->asSomeone(static fn (): bool => $gone->save());
            $last = (int) DB::table('audit_entries')->max('id');

            (require database_path(self::MIGRATION))->up();

            $this->assertSame(0, DB::table('audit_entries')->where('id', '>', $last)->count());
            $this->assertSame(Level::View, $this->fresh($role)->levels()->all()['money']);
        } finally {
            DB::rollBack();
        }
    }

    /**
     * The starting system admin role, by its starting key.
     */
    private function startingSystemAdmin(): Role
    {
        $role = $this->app->make(RoleHoldings::class)->inUse()->where('starting_key', StartingRoles::keyOf(StartingRoles::SYSTEM_ADMIN))->orderBy('id')->first();
        $this->assertInstanceOf(Role::class, $role);

        return $role;
    }

    /**
     * A role's levels as an install before this change made the system admin's: money at view.
     *
     * @param  Role  $role  The role.
     */
    private function asInstalled(Role $role): AreaLevels
    {
        return new AreaLevels(['money' => Level::View] + $role->levels()->all());
    }

    /**
     * The role as stored now.
     *
     * @param  Role  $role  The role.
     */
    private function fresh(Role $role): Role
    {
        return $this->stored(Role::class)->findOrFail($role->id);
    }

    /**
     * Change a role's name and levels, as the command line would.
     *
     * @param  Role  $role  The role.
     * @param  ?string  $name  Its new name; null to keep it.
     * @param  AreaLevels  $levels  Its new levels.
     */
    private function change(Role $role, ?string $name, AreaLevels $levels): void
    {
        $this->assertInstanceOf(Role::class, $this->asSomeone(fn (): Role|Refusal => $this->app->make(RoleService::class)->change($role, $name, $levels, null, ActedBy::system())));
    }
}
