<?php

declare(strict_types=1);

namespace Tests\Unit\Permissions;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Enums\Permissions\CatalogueLevel;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\LevelPermissions;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Api\Catalogue\PermissionTables;

/**
 * What a level includes is what the permission tables written by hand say (docs/design.md PRM-2, D58):
 * each area's level includes exactly the permissions of that area at that level or below, a permission
 * that stands apart is held only by name, and one at none is held by no role. So a permission moved to
 * another level fails here by name until its table's row is changed with it.
 */
final class LevelPermissionsTest extends TestCase
{
    /** @var array<string, array{area: string, level: string}> */
    private static array $catalogue;

    #[\Override]
    public static function setUpBeforeClass(): void
    {
        self::$catalogue = PermissionTables::all();
    }

    public function test_each_level_of_each_area_includes_the_catalogue_s_permissions_at_or_below_it(): void
    {
        $ladder = ['view' => 1, 'edit' => 2, 'manage' => 3];
        $this->assertSame(['none', 'view', 'edit', 'manage'], array_map(static fn (Level $level): string => $level->value, Level::cases()));
        foreach (Area::cases() as $area) {
            foreach (Level::cases() as $level) {
                $expected = [];
                foreach (self::$catalogue as $key => $row) {
                    $at = $ladder[$row['level']] ?? null;
                    if ($row['area'] === $area->value && $at !== null && $at <= ($ladder[$level->value] ?? 0)) {
                        $expected[] = $key;
                    }
                }
                $this->assertSame($expected, $this->keys(LevelPermissions::includedBy($area, $level)), "{$area->value} at {$level->value}");
            }
        }
    }

    public function test_where_each_permission_sits_is_its_table_s(): void
    {
        $this->assertEqualsCanonicalizing(array_keys(self::$catalogue), $this->keys(Permission::cases()));
        foreach (Permission::cases() as $permission) {
            $this->assertArrayHasKey($permission->value, self::$catalogue, "{$permission->value} has a row in its area's table.");
            $this->assertSame(self::$catalogue[$permission->value]['area'], $permission->area()->value, $permission->value);
            $this->assertSame(self::$catalogue[$permission->value]['level'], CatalogueLevel::of($permission)->value, $permission->value);
            $this->assertSame(self::$catalogue[$permission->value]['level'] === 'apart', LevelPermissions::standsApart($permission), $permission->value);
        }
    }

    public function test_a_role_gives_its_levels_and_only_the_permissions_apart_it_carries(): void
    {
        $everything = AreaLevels::everywhere(Level::Manage);
        $given = $this->keys(LevelPermissions::givenBy($everything, [Permission::ReportsReportRunExportPersonalData, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]));

        foreach (self::$catalogue as $key => $row) {
            $expected = in_array($row['level'], ['view', 'edit', 'manage'], true) || $key === Permission::ReportsReportRunExportPersonalData->value;
            $this->assertSame($expected, in_array($key, $given, true), $key);
        }
        $this->assertSame([], LevelPermissions::givenBy(AreaLevels::everywhere(Level::None), []));
    }

    public function test_a_role_with_the_global_admin_permission_gives_every_level_and_every_permission_apart_whatever_its_levels(): void
    {
        $given = $this->keys(LevelPermissions::givenBy(AreaLevels::everywhere(Level::None), [Permission::SystemGlobalAdmin]));

        foreach (self::$catalogue as $key => $row) {
            $this->assertSame($row['level'] !== 'none', in_array($key, $given, true), $key);
        }
        $this->assertSame($given, $this->keys(LevelPermissions::givenByAnyRole()));
    }

    public function test_the_permissions_no_role_gives_and_so_no_key_holds_are_these_and_searching_is_not_one(): void
    {
        $none = array_values(array_diff($this->keys(Permission::cases()), $this->keys(LevelPermissions::givenByAnyRole())));

        $this->assertSame([
            'members.signIn.own', 'system.queue.work', 'members.agreementSignature.mine.create', 'members.membershipInvitation.respond',
            'members.joining.mine.create', 'members.handOver.use', 'members.linkSession.mine.delete', 'members.websiteDirectory.own',
            'members.websiteDirectory.view', 'members.appData.own', 'members.recurringItem.take', 'members.itemWaitlistEntry.mine.create', 'money.paymentMethod.change',
            'messages.notificationPreference.mine.edit', 'messages.textConsent.give', 'messages.subscription.own',
            'messages.document.mine.view', 'reports.savedView.own', 'access.badgeEnrollment.mine.create', 'events.event.mine.view',
            'events.class.schedule', 'events.registration.register', 'events.eventRegistration.mine.confirmAddress', 'events.calendarFeed.mine.resetAddress',
            'events.classRequest.mine.create', 'events.teachingOffer.mine.create', 'events.teachingOffer.mine.delete', 'events.instructorApplication.mine.create',
            'events.instructorApplication.mine.delete', 'events.changeRequest.make', 'events.noShowAppeal.mine.create', 'events.timeEntry.record',
            'events.eventWalkInCode.mine.create',
        ], $none);
        $this->assertCount(192, LevelPermissions::givenByAnyRole(), 'A role, and so a key, may be given 192 permissions.');
        $this->assertContains(Permission::SystemSearchView, Permission::SystemSearchMineView, LevelPermissions::givenByAnyRole(), 'A key may be given the permission to search.');
    }

    public function test_a_role_has_a_level_in_every_area_and_no_other(): void
    {
        $levels = AreaLevels::everywhere(Level::View)->all();
        unset($levels['money']);

        $this->expectException(\InvalidArgumentException::class);
        new AreaLevels($levels);
    }

    /**
     * The keys of some permissions.
     *
     * @param  list<Permission>  $permissions  The permissions.
     * @return list<string>
     */
    private function keys(array $permissions): array
    {
        return array_map(static fn (Permission $permission): string => $permission->value, $permissions);
    }
}
