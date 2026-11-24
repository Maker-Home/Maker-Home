<?php

declare(strict_types=1);

namespace Tests\Unit\Access;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Relationship;
use App\Support\Permissions\RoleDefinition;
use App\Support\Permissions\StartingRoles;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Api\Catalogue\AccessPermissions;

/**
 * The permission keys of the area access (docs/design.md PRM-1, PRM-2, PRM-12, PRM-14, ACC-4, ACC-8,
 * ACC-13): the check of the first slice of access, the badge's, the access card's and the others of the
 * area. Each sits in the area access at its level, with its marks, as its row in the table says; no
 * permission of the printed code is left; and the system admin's starting role gives every one but the
 * enrolling of one's own phone.
 */
final class AccessPermissionsTest extends TestCase
{
    /** The keys, by their values. */
    private const array KEYS = ['access.access.check', 'access.toolSession.end', 'access.badgeEnrollment.mine.create', 'access.badgeEnrollment.view', 'access.badgeEnrollment.delete', 'access.accessCard.view', 'access.accessCard.create', 'access.accessCard.delete', 'access.hardware.view', 'access.hardwareRelease.view', 'access.hardware.create', 'access.hardware.delete', 'access.hardware.edit', 'access.hardware.endDemonstration', 'access.hardware.installRelease', 'access.hardware.startDemonstration', 'access.hardwareRelease.create', 'access.hardwareRelease.delete', 'access.tool.view', 'access.tool.create', 'access.tool.delete', 'access.tool.edit', 'access.area.view', 'access.area.create', 'access.area.delete', 'access.area.edit', 'access.area.returnToService', 'access.area.takeOutOfService', 'access.tool.returnToService', 'access.tool.takeOutOfService', 'access.accessRecord.view', 'access.toolSession.view', 'access.presence.view'];

    public function test_each_key_has_its_area_level_and_marks_and_its_row(): void
    {
        $this->assertSame(self::KEYS, array_keys(AccessPermissions::ROWS));
        $this->assertSame(
            self::KEYS,
            array_values(array_map(static fn (Permission $permission): string => $permission->value, array_filter(Permission::cases(), static fn (Permission $permission): bool => $permission->area() === Area::Access))),
            'The area holds these and no other.',
        );
        foreach (self::KEYS as $key) {
            $permission = Permission::from($key);
            $row = AccessPermissions::ROWS[$key];
            $this->assertSame($row['level'], $permission->level()->value ?? 'apart', $key);
            $this->assertSame($row['relationships'], array_map(static fn (Relationship $relationship): string => $relationship->value, $permission->relationships()), "{$key}: only the relationships its row names give it.");
            $this->assertSame($row['readsPersonalData'], $permission->readsPersonalData(), $key);
            $this->assertSame($row['heldInGoodStanding'], $permission->heldInGoodStanding(), "{$key}: good standing gives it only where its row says so, seeing tools alone.");
            $this->assertSame($row['mayBeLimitedTo'], array_map(static fn (HoldingLimitType $type): string => $type->value, $permission->mayBeLimitedTo()), "{$key}: a holding of it is limited as its row says.");
        }
    }

    public function test_the_check_is_at_manage_for_a_key_and_reads_no_personal_data(): void
    {
        $this->assertSame(Level::Manage, Permission::AccessCheckStart->level());
        $this->assertFalse(Permission::AccessCheckStart->readsPersonalData(), 'So a key that holds it needs no end and no export permission.');
    }

    public function test_no_permission_of_the_printed_code_is_left(): void
    {
        foreach (Permission::cases() as $permission) {
            $this->assertStringNotContainsString('printedCode', $permission->value, 'The printed code is withdrawn, with its permissions.');
        }
    }

    public function test_reading_the_access_record_is_at_view_and_reads_personal_data(): void
    {
        $this->assertSame(Level::View, Permission::AccessRecordView->level());
        $this->assertTrue(Permission::AccessRecordView->readsPersonalData(), 'Who went in when is personal data (SEC-8).');
    }

    public function test_the_system_admins_starting_role_gives_all_four(): void
    {
        $roles = array_values(array_filter(StartingRoles::all(), static fn (RoleDefinition $role): bool => $role->name === StartingRoles::SYSTEM_ADMIN));
        $this->assertCount(1, $roles);
        $given = array_map(static fn (Permission $permission): string => $permission->value, $roles[0]->gives());

        foreach (self::KEYS as $key) {
            if ($key === Permission::AccessBadgeEnrollmentMineCreate->value) {
                $this->assertNotContains($key, $given, 'Enrolling a phone is a person\'s own alone, which no role gives.');

                continue;
            }
            $this->assertContains($key, $given, $key);
        }
    }

    public function test_assigning_and_unassigning_a_card_stand_apart_for_a_person_only_and_a_person_sees_and_unassigns_their_own(): void
    {
        $this->assertSame([null, []], [Permission::AccessAccessCardCreate->level(), Permission::AccessAccessCardCreate->relationships()]);
        $this->assertSame([null, [Relationship::Own]], [Permission::AccessAccessCardDelete->level(), Permission::AccessAccessCardDelete->relationships()]);
        $this->assertSame([Level::View, [Relationship::Own], true], [Permission::AccessAccessCardView->level(), Permission::AccessAccessCardView->relationships(), Permission::AccessAccessCardView->readsPersonalData()]);
    }

    public function test_enrolling_a_phone_is_ones_own_alone_and_listing_and_revoking_are_also_a_roles(): void
    {
        $this->assertSame([Level::None, [Relationship::Own]], [Permission::AccessBadgeEnrollmentMineCreate->level(), Permission::AccessBadgeEnrollmentMineCreate->relationships()]);
        $this->assertSame([Level::View, [Relationship::Own], true], [Permission::AccessBadgeEnrollmentView->level(), Permission::AccessBadgeEnrollmentView->relationships(), Permission::AccessBadgeEnrollmentView->readsPersonalData()]);
        $this->assertSame([null, [Relationship::Own]], [Permission::AccessBadgeEnrollmentDelete->level(), Permission::AccessBadgeEnrollmentDelete->relationships()]);
    }
}
