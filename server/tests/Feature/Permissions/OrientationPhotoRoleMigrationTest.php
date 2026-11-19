<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use App\Enums\Catalogue\Permission;
use App\Models\Permissions\Role;
use App\Services\Permissions\RoleHoldings;
use App\Services\Permissions\RoleService;
use App\Support\ActedBy;
use App\Support\Permissions\RoleDefinition;
use App\Support\Permissions\StartingRoles;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;

/**
 * Keeping a person's orientation photo goes to each starting role that records an identity check
 * (docs/design.md MEM-13, MEM-18, PRM-3): a fresh install gives it to those roles and to no other, and
 * the migration gives it to such a role of a system already installed, found by its starting key
 * whatever it is called now, through the roles' service and audited as the system's doing, and passes
 * over a role that records no check. Run again, it changes nothing. The starting roles are the run's own,
 * so each case gives them back as they were.
 */
final class OrientationPhotoRoleMigrationTest extends PermissionsTestCase
{
    /** The migration, by its file. */
    private const string MIGRATION = 'migrations/2026_11_18_410102_give_keeping_an_orientation_photo_to_the_roles_that_record_an_identity_check.php';

    public function test_a_fresh_install_gives_it_to_each_role_that_records_an_identity_check_and_no_other(): void
    {
        $gives = static fn (Permission $permission): array => array_values(array_map(
            static fn (RoleDefinition $role): string => $role->name,
            array_filter(StartingRoles::all(), static fn (RoleDefinition $role): bool => in_array($permission, $role->gives(), true)),
        ));

        $this->assertSame($gives(Permission::MembersIdentityCheckRecord), $gives(Permission::MembersOrientationPhotoSet));
        $this->assertSame([StartingRoles::SYSTEM_ADMIN, StartingRoles::BOARD, StartingRoles::MEMBERSHIP, 'Employee'], $gives(Permission::MembersOrientationPhotoSet));
    }

    public function test_a_starting_role_that_records_a_check_is_given_it_whatever_it_is_called_now_and_one_that_does_not_is_not(): void
    {
        $employee = $this->starting('Employee');
        $treasurer = $this->starting('Treasurer');
        $asMade = [$employee->name, $this->apart($employee)];
        try {
            $this->changeApart($employee, array_values(array_filter($asMade[1], static fn (Permission $permission): bool => $permission !== Permission::MembersOrientationPhotoSet)), 'Renamed by an admin');
            $this->assertNotContains(Permission::MembersOrientationPhotoSet, $this->apart($employee));
            $last = (int) DB::table('audit_entries')->max('id');

            (require database_path(self::MIGRATION))->up();

            $this->assertContains(Permission::MembersOrientationPhotoSet, $this->apart($employee));
            $this->assertContains(Permission::MembersSignInAddressChangeForAnother, $this->apart($employee), 'What it carried stays.');
            $this->assertNotContains(Permission::MembersOrientationPhotoSet, $this->apart($treasurer), 'A role that records no check is passed over.');
            $entries = DB::table('audit_entries')->where('id', '>', $last)->get(['actor_type', 'cause']);
            $this->assertNotEmpty($entries, 'The change is on the audit path.');
            foreach ($entries as $entry) {
                $this->assertSame(['system', 'install:startingRoles'], [$entry->actor_type, $entry->cause]);
            }

            $last = (int) DB::table('audit_entries')->max('id');
            (require database_path(self::MIGRATION))->up();
            $this->assertSame(0, DB::table('audit_entries')->where('id', '>', $last)->count(), 'Run again, it changes nothing.');
        } finally {
            $this->changeApart($employee, $asMade[1], $asMade[0]);
        }
    }

    /**
     * A starting role, by its starting key.
     *
     * @param  string  $name  Its starting name.
     */
    private function starting(string $name): Role
    {
        $role = $this->app->make(RoleHoldings::class)->inUse()->where('starting_key', StartingRoles::keyOf($name))->orderBy('id')->first();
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
