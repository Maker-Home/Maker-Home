<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Support\Api\TokenChoice;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\LevelPermissions;
use App\Support\Permissions\StartingRoles;

/**
 * Recording an identity check and reading the checks stand apart from the levels, and nobody loses either
 * (docs/design.md MEM-18, MEM-22, PRM-2, PRM-3). Until now the members area gave them: recording at edit
 * or above, reading at view or above, which is the rule this test holds as what was held before. A fresh
 * install's starting roles carry each by name exactly where their members level gave it. A personal token
 * narrowed to entries of the choice reaches each through the same entries as before, so what its person
 * holds decides it as before.
 */
final class IdentityCheckApartMigrationTest extends PermissionsTestCase
{
    /** The two permissions. */
    private const array TWO = [Permission::MembersIdentityCheckCreate, Permission::MembersIdentityCheckView];

    public function test_both_stand_apart_and_no_level_gives_either(): void
    {
        foreach (self::TWO as $permission) {
            $this->assertTrue(LevelPermissions::standsApart($permission), "{$permission->value} stands apart.");
            $this->assertNotContains($permission, LevelPermissions::includedBy(Area::Members, Level::Manage));
        }
    }

    public function test_a_fresh_installs_starting_roles_carry_each_exactly_where_their_members_level_gave_it(): void
    {
        foreach (StartingRoles::all() as $role) {
            $this->assertSame(self::before($role->levels), array_values(array_filter(self::TWO, static fn (Permission $permission): bool => in_array($permission, $role->gives(), true))), $role->name);
        }
    }

    public function test_a_narrowed_personal_token_reaches_each_through_the_entries_it_did_before(): void
    {
        $this->assertSame([TokenScope::MembersChange], TokenChoice::entriesIncluding(Permission::MembersIdentityCheckCreate, true), 'Recording a check: members, read and change.');
        $this->assertTrue(TokenChoice::needsRolePowers(Permission::MembersIdentityCheckCreate), 'Recording a check asks the admin work beside it.');
        $this->assertSame([TokenScope::MembersRead, TokenScope::MembersChange], TokenChoice::entriesIncluding(Permission::MembersIdentityCheckView, Permission::MembersIdentityCheckMineView, false), 'Reading the checks: members, read.');
        $this->assertFalse(TokenChoice::needsRolePowers(Permission::MembersIdentityCheckView, Permission::MembersIdentityCheckMineView), 'A person reads their own checks without the admin work.');
    }

    /**
     * What a record with these levels held of the two before they stood apart: recording at members edit
     * or above, reading at members view or above.
     *
     * @param  AreaLevels  $levels  Its levels.
     * @return list<Permission>
     */
    private static function before(AreaLevels $levels): array
    {
        $members = $levels->of(Area::Members);

        return array_values(array_filter([
            $members->includes(Level::Edit) ? Permission::MembersIdentityCheckCreate : null,
            $members->includes(Level::View) ? Permission::MembersIdentityCheckView : null,
        ]));
    }
}
