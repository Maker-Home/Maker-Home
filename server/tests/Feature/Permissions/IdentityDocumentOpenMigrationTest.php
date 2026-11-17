<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use App\Enums\Catalogue\Permission;
use App\Models\Permissions\Role;
use App\Services\Permissions\RoleHoldings;
use App\Services\Permissions\RoleService;
use App\Support\Permissions\RoleDefinition;
use App\Support\Permissions\StartingRoles;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;

/**
 * The migration that gives the starting Membership and Board roles of a system already installed opening
 * and keeping the image of an identity document (docs/design.md SEC-35, PRM-3): each, found by its starting
 * key whatever it is called now, gains `members.identityDocument.open` and `members.identityDocument.set`,
 * whichever it lacks, through the roles' service and audited as the system's doing, and running it again
 * changes nothing. A fresh install gives both to those two roles and to no other but the system admin's. The starting roles are the run's own, so each case gives them
 * back as they were.
 */
final class IdentityDocumentOpenMigrationTest extends PermissionsTestCase
{
    /** The migration, by its file. */
    private const string MIGRATION = 'migrations/2026_11_18_280101_give_the_membership_and_board_roles_opening_an_identity_document.php';

    /** What the migration gives. */
    private const array GIVEN = [Permission::MembersIdentityDocumentOpen, Permission::MembersIdentityDocumentSet];

    public function test_a_fresh_install_gives_both_to_the_membership_role_and_the_board_alone_of_the_roles_with_levels(): void
    {
        foreach (self::GIVEN as $permission) {
            $holders = array_values(array_map(
                static fn (RoleDefinition $role): string => $role->name,
                array_filter(StartingRoles::all(), static fn (RoleDefinition $role): bool => in_array($permission, $role->gives(), true)),
            ));

            $this->assertSame([StartingRoles::SYSTEM_ADMIN, StartingRoles::BOARD, StartingRoles::MEMBERSHIP], $holders, $permission->value);
        }
    }

    public function test_the_starting_roles_are_given_it_whatever_they_are_called_now(): void
    {
        $roles = [$this->starting(StartingRoles::MEMBERSHIP), $this->starting(StartingRoles::BOARD)];
        $asMade = array_map(fn (Role $role): array => [$role->name, $this->apart($role)], $roles);
        try {
            // The membership role lacks both, and the board only keeping one.
            $this->changeApart($roles[0], array_values(array_filter($asMade[0][1], static fn (Permission $permission): bool => ! in_array($permission, self::GIVEN, true))), 'Renamed by an admin 0');
            $this->changeApart($roles[1], array_values(array_filter($asMade[1][1], static fn (Permission $permission): bool => $permission !== Permission::MembersIdentityDocumentSet)), 'Renamed by an admin 1');
            $this->assertNotContains(Permission::MembersIdentityDocumentOpen, $this->apart($roles[0]));
            $this->assertNotContains(Permission::MembersIdentityDocumentSet, $this->apart($roles[1]));
            $last = (int) DB::table('audit_entries')->max('id');

            (require database_path(self::MIGRATION))->up();

            foreach ($roles as $role) {
                foreach (self::GIVEN as $permission) {
                    $this->assertContains($permission, $this->apart($role));
                }
                $values = array_map(static fn (Permission $permission): string => $permission->value, $this->apart($role));
                $this->assertCount(count(array_unique($values)), $values, 'Nothing is given twice.');
            }
            $this->assertContains(Permission::MembersPersonSuspend, $this->apart($roles[1]), 'What it carried stays.');
            $entries = DB::table('audit_entries')->where('id', '>', $last)->get(['actor_type', 'cause']);
            $this->assertNotEmpty($entries, 'The change is on the audit path.');
            foreach ($entries as $entry) {
                $this->assertSame(['system', 'install:startingRoles'], [$entry->actor_type, $entry->cause]);
            }

            $last = (int) DB::table('audit_entries')->max('id');
            (require database_path(self::MIGRATION))->up();
            $this->assertSame(0, DB::table('audit_entries')->where('id', '>', $last)->count(), 'Run again, it changes nothing.');
        } finally {
            foreach ($roles as $index => $role) {
                $this->changeApart($role, $asMade[$index][1], $asMade[$index][0]);
            }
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
     * Change what a role carries apart, and its name, as an admin would.
     *
     * @param  Role  $role  The role.
     * @param  list<Permission>  $apart  What it is to carry.
     * @param  string  $name  Its name.
     */
    private function changeApart(Role $role, array $apart, string $name): void
    {
        $this->assertInstanceOf(Role::class, $this->asSomeone(fn (): Role|Refusal => $this->app->make(RoleService::class)->change($role, $name, null, $apart, null)));
    }
}
