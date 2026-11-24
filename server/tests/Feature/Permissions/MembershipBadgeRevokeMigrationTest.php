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
 * The migration that gives the starting Membership role of a system already installed revoking another
 * person's phone enrolled for the badge (docs/design.md ACC-18, ACC-28, PRM-3): found by its starting key
 * whatever it is called now, it gains `access.badgeEnrollment.revoke`, through the roles' service and
 * audited as the system's doing, and running it again changes nothing. A fresh install gives it to that
 * role and to no other but the system admin's. The starting role is the run's own, so each case gives it
 * back as it was.
 */
final class MembershipBadgeRevokeMigrationTest extends PermissionsTestCase
{
    /** The migration, by its file. */
    private const string MIGRATION = 'migrations/2026_11_17_860101_give_the_membership_role_revoking_another_persons_badge_phone.php';

    public function test_a_fresh_install_gives_it_to_the_membership_role_alone_of_the_roles_with_levels(): void
    {
        $holders = array_values(array_map(
            static fn (RoleDefinition $role): string => $role->name,
            array_filter(StartingRoles::all(), static fn (RoleDefinition $role): bool => in_array(Permission::AccessBadgeEnrollmentDelete, Permission::AccessBadgeEnrollmentMineDelete, $role->gives(), true)),
        ));

        $this->assertSame([StartingRoles::SYSTEM_ADMIN, 'Membership'], $holders);
        $this->assertContains(Permission::AccessBadgeEnrollmentDelete, Permission::AccessBadgeEnrollmentMineDelete, $this->apart($this->startingMembership()));
    }

    public function test_the_starting_membership_role_is_given_it_whatever_it_is_called_now(): void
    {
        $role = $this->startingMembership();
        $asMade = [$role->name, $this->apart($role)];
        try {
            $this->changeApart($role, array_values(array_filter($asMade[1], static fn (Permission $permission): bool => $permission !== Permission::AccessBadgeEnrollmentDelete, Permission::AccessBadgeEnrollmentMineDelete)), 'Renamed by an admin');
            $this->assertNotContains(Permission::AccessBadgeEnrollmentDelete, Permission::AccessBadgeEnrollmentMineDelete, $this->apart($role));
            $last = (int) DB::table('audit_entries')->max('id');

            (require database_path(self::MIGRATION))->up();

            $this->assertContains(Permission::AccessBadgeEnrollmentDelete, Permission::AccessBadgeEnrollmentMineDelete, $this->apart($role));
            $this->assertContains(Permission::MembersPersonChangeSignInAddress, $this->apart($role), 'What it carried stays.');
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

    /**
     * The starting membership role, by its starting key.
     */
    private function startingMembership(): Role
    {
        $role = $this->app->make(RoleHoldings::class)->inUse()->where('starting_key', StartingRoles::keyOf('Membership'))->orderBy('id')->first();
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
