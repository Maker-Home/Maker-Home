<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use App\Enums\Catalogue\Permission;
use App\Models\Permissions\Role;
use App\Services\Permissions\RoleHoldings;
use App\Services\Permissions\RoleService;
use App\Support\ActedBy;
use App\Support\Permissions\StartingRoles;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;

/**
 * The migration that gives the starting System admin role of a system already installed the mark of a
 * first-party frontend (docs/design.md PRM-3, PRM-12, API-17, API-13): found by its starting key whatever
 * it is called now, it gains `system.signIn.pass` where it still carries the global admin permission and
 * stating a caller's address, through the roles' service and audited as the system's doing; a role an
 * admin has taken stating a caller's address from is left alone; and running it on a role that holds the
 * mark changes nothing. The starting role is the run's own, so each case gives it back as it was.
 */
final class SystemAdminMarkMigrationTest extends PermissionsTestCase
{
    /** The migration, by its file. */
    private const string MIGRATION = 'migrations/2026_11_14_004900_give_the_system_admin_role_the_mark_of_a_first_party_frontend.php';

    public function test_the_starting_system_admin_role_is_given_the_mark_whatever_it_is_called_now(): void
    {
        $role = $this->startingSystemAdmin();
        $asMade = [$role->name, $this->apart($role)];
        try {
            $this->changeApart($role, array_values(array_filter($asMade[1], static fn (Permission $permission): bool => $permission !== Permission::SystemSignInPass)), 'Renamed by an admin');
            $this->assertNotContains(Permission::SystemSignInPass, $this->apart($role));
            $last = (int) DB::table('audit_entries')->max('id');

            (require database_path(self::MIGRATION))->up();

            $this->assertContains(Permission::SystemSignInPass, $this->apart($role));
            $this->assertContains(Permission::SystemGlobalAdmin, $this->apart($role));
            $entries = DB::table('audit_entries')->where('id', '>', $last)->get(['actor_type', 'cause']);
            $this->assertNotEmpty($entries, 'The change is on the audit path.');
            foreach ($entries as $entry) {
                $this->assertSame(['system', 'install:startingRoles'], [$entry->actor_type, $entry->cause]);
            }

            $last = (int) DB::table('audit_entries')->max('id');
            (require database_path(self::MIGRATION))->up();
            $this->assertSame(0, DB::table('audit_entries')->where('id', '>', $last)->count(), 'Run again, it changes nothing.');
        } finally {
            $this->changeApart($role, $asMade[1], $asMade[0]);
        }
    }

    public function test_a_system_admin_role_that_no_longer_states_a_callers_address_is_left_alone(): void
    {
        $role = $this->startingSystemAdmin();
        $asMade = $this->apart($role);
        try {
            $this->changeApart($role, array_values(array_filter($asMade, static fn (Permission $permission): bool => ! in_array($permission, [Permission::SystemSignInPass, Permission::SystemCallerAddressState], true))), null);

            (require database_path(self::MIGRATION))->up();

            $this->assertNotContains(Permission::SystemSignInPass, $this->apart($role));
        } finally {
            $this->changeApart($role, $asMade, null);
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
     * The permissions apart a role carries now.
     *
     * @param  Role  $role  The role.
     * @return list<Permission>
     */
    private function apart(Role $role): array
    {
        return $this->app->make(RoleHoldings::class)->apartOf([$role])[$role->id] ?? [];
    }

    /**
     * Change what a role carries apart, and its name where one is given, as an admin would.
     *
     * @param  Role  $role  The role.
     * @param  list<Permission>  $apart  What it is to carry.
     * @param  ?string  $name  Its new name; null to keep it.
     */
    private function changeApart(Role $role, array $apart, ?string $name): void
    {
        $this->assertInstanceOf(Role::class, $this->asSomeone(fn (): Role|Refusal => $this->app->make(RoleService::class)->change($role, $name, null, $apart, ActedBy::system())));
    }
}
