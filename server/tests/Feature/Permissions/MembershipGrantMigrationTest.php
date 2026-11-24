<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Enums\WorkingTable;
use App\Models\Permissions\Role;
use App\Models\Permissions\RoleGrant;
use App\Models\Permissions\RoleNeededCertification;
use App\Models\Permissions\RolePermissionApart;
use App\Models\Queues\QueueRole;
use App\Services\Audit\MigrationWindow;
use App\Services\Audit\WorkingStore;
use App\Services\Permissions\RoleHoldings;
use App\Services\Permissions\RoleService;
use App\Support\ActedBy;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\StartingRoles;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;

/**
 * The starting Membership role holds certifications at edit, so it grants a certification by hand and
 * neither revokes one nor defines one (docs/design.md PRM-3, MEM-22): a fresh install makes it so, and the
 * migration raises it from view on a system already installed, found by its starting key whatever it is
 * called now, through the roles' service and audited as the system's doing. A level an admin set to none
 * or to manage is left alone, as is a role an admin made, which has no starting key; running it again
 * changes nothing, and an install with no roles changes nothing. The starting role is the run's own, so
 * each case gives it back as it was.
 */
final class MembershipGrantMigrationTest extends PermissionsTestCase
{
    /** The migration, by its file. */
    private const string MIGRATION = 'migrations/2026_11_19_487101_give_the_membership_role_the_grant_of_a_certification.php';

    public function test_a_fresh_install_makes_the_membership_role_grant_but_neither_revoke_nor_define(): void
    {
        $gives = $this->app->make(RoleHoldings::class)->gives($this->startingMembership());

        $this->assertContains(Permission::CertificationsCertificationHoldingCreate, $gives);
        $this->assertNotContains(Permission::CertificationsCertificationHoldingRevoke, $gives);
        $this->assertNotContains(Permission::CertificationsCertificationManage, $gives);
    }

    public function test_an_installed_membership_role_is_raised_to_edit_whatever_it_is_called_now(): void
    {
        $role = $this->startingMembership();
        $asMade = [$role->name, $role->levels()];
        try {
            $this->change($role, 'Renamed by an admin', $this->withCertifications($role, Level::View));
            $last = (int) DB::table('audit_entries')->max('id');

            (require database_path(self::MIGRATION))->up();

            $this->assertEquals($this->withCertifications($role, Level::Edit), $this->fresh($role)->levels());
            $this->assertSame('Renamed by an admin', $this->fresh($role)->name);
            $entry = DB::table('audit_entries')->where('id', '>', $last)->sole(['actor_type', 'cause', 'record_public_id']);
            $this->assertSame(['system', 'install:startingRoles', $role->public_id], [$entry->actor_type, $entry->cause, $entry->record_public_id], 'One change, on the audit path.');

            $last = (int) DB::table('audit_entries')->max('id');
            (require database_path(self::MIGRATION))->up();
            $this->assertSame(0, DB::table('audit_entries')->where('id', '>', $last)->count(), 'Run again, it changes nothing.');
        } finally {
            $this->change($role, $asMade[0], $asMade[1]);
        }
    }

    public function test_a_level_an_admin_set_to_none_or_to_manage_is_left_alone(): void
    {
        $role = $this->startingMembership();
        $asMade = $role->levels();
        try {
            foreach ([Level::None, Level::Manage] as $level) {
                $this->change($role, null, $this->withCertifications($role, $level));

                (require database_path(self::MIGRATION))->up();

                $this->assertSame($level, $this->fresh($role)->levels()->all()['certifications'], $level->value);
            }
        } finally {
            $this->change($role, null, $asMade);
        }
    }

    public function test_a_role_an_admin_made_is_left_alone(): void
    {
        $made = $this->role(['members' => 'manage', 'certifications' => 'view']);

        (require database_path(self::MIGRATION))->up();

        $this->assertNull($this->fresh($made)->starting_key);
        $this->assertSame(Level::View, $this->fresh($made)->levels()->all()['certifications']);
    }

    public function test_an_install_with_no_roles_changes_nothing(): void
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
                foreach ([RoleGrant::class, RolePermissionApart::class, RoleNeededCertification::class, QueueRole::class, Role::class] as $model) {
                    foreach ($this->stored($model)->get() as $row) {
                        $row->delete();
                    }
                }
            });
            $last = (int) DB::table('audit_entries')->max('id');

            (require database_path(self::MIGRATION))->up();

            $this->assertSame(0, DB::table('roles')->count());
            $this->assertSame(0, DB::table('audit_entries')->where('id', '>', $last)->count());
        } finally {
            DB::rollBack();
        }
    }

    /**
     * The starting membership role, by its starting key.
     */
    private function startingMembership(): Role
    {
        $role = $this->app->make(RoleHoldings::class)->inUse()->where('starting_key', StartingRoles::keyOf(StartingRoles::MEMBERSHIP))->orderBy('id')->first();
        $this->assertInstanceOf(Role::class, $role);

        return $role;
    }

    /**
     * A role's levels with certifications at the level given.
     *
     * @param  Role  $role  The role.
     * @param  Level  $level  The certifications level.
     */
    private function withCertifications(Role $role, Level $level): AreaLevels
    {
        return new AreaLevels(['certifications' => $level] + $this->fresh($role)->levels()->all());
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
