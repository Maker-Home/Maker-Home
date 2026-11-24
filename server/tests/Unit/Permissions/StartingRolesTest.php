<?php

declare(strict_types=1);

namespace Tests\Unit\Permissions;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\LevelPermissions;
use App\Support\Permissions\RoleDefinition;
use App\Support\Permissions\StartingRoles;
use PHPUnit\Framework\TestCase;

/**
 * The starting roles are PRM-3's table (docs/design.md PRM-3, question 52's recommendation, D175, R59):
 * the levels row by row, the permissions apart where PRM-3 puts them, only the treasurer's role and the
 * system admin able to create and change a plan and to raise an invoice by hand, and the system admin given every permission (D295).
 * The instructor's and the shop steward's rows are left out until a holding can carry its limit
 * (PRM-5).
 */
final class StartingRolesTest extends TestCase
{
    /** PRM-3's table: role, then members, money, events, certifications, access, messages, reports, system. */
    private const array TABLE = [
        'System admin' => ['manage', 'manage', 'manage', 'manage', 'manage', 'manage', 'manage', 'manage'],
        'Board member' => ['manage', 'view', 'view', 'view', 'view', 'manage', 'manage', 'none'],
        'Membership' => ['manage', 'edit', 'view', 'edit', 'view', 'edit', 'view', 'none'],
        'Treasurer' => ['view', 'manage', 'view', 'none', 'none', 'none', 'view', 'none'],
        'Events' => ['view', 'edit', 'manage', 'view', 'none', 'edit', 'view', 'none'],
        'Communications' => ['view', 'none', 'view', 'none', 'none', 'manage', 'view', 'none'],
        'Employee' => ['edit', 'view', 'edit', 'none', 'none', 'none', 'none', 'none'],
    ];

    public function test_the_levels_are_prm_3_s_table(): void
    {
        $roles = StartingRoles::all();
        $this->assertSame(array_keys(self::TABLE), array_map(static fn (RoleDefinition $role): string => $role->name, $roles), 'Instructor and Shop steward wait for a holding\'s limit.');
        foreach ($roles as $role) {
            $levels = array_map(static fn (Level $level): string => $level->value, array_values($role->levels->all()));
            $this->assertSame(self::TABLE[$role->name], $levels, $role->name);
        }
    }

    public function test_the_permissions_apart_are_where_prm_3_puts_them(): void
    {
        $holders = [];
        foreach (StartingRoles::all() as $role) {
            foreach ($role->permissionsApart as $permission) {
                $holders[$permission->value][] = $role->name;
            }
        }

        $this->assertSame(['System admin'], $holders[Permission::SystemGlobalAdmin->value] ?? []);
        $this->assertSame(['System admin'], $holders[Permission::SystemPluginSettingEdit->value] ?? []);
        $this->assertSame(['Board member'], $holders[Permission::MembersPersonSuspend, Permission::MembersPersonReinstate->value] ?? []);
        $this->assertSame(['System admin', 'Board member'], $holders[Permission::ReportsReportRunExportPersonalData->value] ?? []);
        $this->assertSame(['System admin'], $holders[Permission::MembersSecondFactorReset->value] ?? []);
        $this->assertSame(['System admin'], $holders[Permission::MembersPersonalTokenDelete, Permission::MembersPersonalTokenView, Permission::MembersSignInSessionDelete, Permission::MembersSignInSessionView->value] ?? []);
        $this->assertSame(['System admin'], $holders[Permission::MembersPersonMergeWithSignIn->value] ?? []);
        $this->assertSame(['System admin', 'Membership', 'Employee'], $holders[Permission::MembersPersonChangeSignInAddress->value] ?? []);
        $this->assertSame(['System admin'], $holders[Permission::SystemCallerAddressState->value] ?? [], 'So a system admin can make a frontend\'s key (PRM-12).');
        $this->assertSame(['System admin'], $holders[Permission::SystemSignInPass->value] ?? [], 'So a system admin can make a first-party frontend\'s key (PRM-12, API-13).');
        $this->assertSame(['Treasurer', 'Events'], $holders[Permission::MoneyPayArrangementDelete, Permission::MoneyPayArrangementEdit->value] ?? [], 'Setting how instructors are paid (INS-3).');
        $this->assertSame(['Board member'], $holders[Permission::EventsEventRegistrationClearNoShowExcuse, Permission::EventsEventRegistrationExcuseNoShow, Permission::EventsNoShowAppealDecline, Permission::EventsRegistrationBlockApprove, Permission::EventsRegistrationBlockDecline, Permission::EventsRegistrationBlockEnd->value] ?? [], 'Deciding a block from registering (EVT-21, PRM-3).');
    }

    public function test_only_the_system_admin_and_the_treasurer_s_role_create_and_change_a_plan(): void
    {
        $giving = [];
        foreach (StartingRoles::all() as $role) {
            if (in_array(Permission::MoneyPlanManage, $role->gives(), true)) {
                $giving[] = $role->name;
            }
        }

        $this->assertSame(['System admin', 'Treasurer'], $giving);
    }

    public function test_only_the_system_admin_and_the_treasurer_s_role_raise_an_invoice_by_hand(): void
    {
        $giving = [];
        foreach (StartingRoles::all() as $role) {
            if (in_array(Permission::MoneyInvoiceCreate, $role->gives(), true)) {
                $giving[] = $role->name;
            }
        }

        $this->assertSame(['System admin', 'Treasurer'], $giving, 'Every line raised by hand carries a typed amount (PAY-19).');
    }

    public function test_the_system_admin_has_every_permission_a_role_can_give(): void
    {
        $admin = StartingRoles::systemAdmin();

        $this->assertSame(LevelPermissions::givenByAnyRole(), $admin->gives());
        $this->assertSame(AreaLevels::everywhere(Level::Manage)->all(), $admin->levels->all(), 'It is stored as what it gives.');
        $this->assertContains(Permission::MembersPersonSuspend, $admin->gives(), 'A permission apart it does not carry by name is given all the same.');
    }

    public function test_only_the_system_admin_gives_roles(): void
    {
        $this->assertSame(StartingRoles::SYSTEM_ADMIN, StartingRoles::systemAdmin()->name);
        foreach (StartingRoles::all() as $role) {
            $this->assertSame($role->name === StartingRoles::SYSTEM_ADMIN, in_array(Permission::SystemGlobalAdmin, $role->gives(), true), $role->name);
        }
    }

    public function test_the_events_role_gives_no_permission_of_access(): void
    {
        $events = array_values(array_filter(StartingRoles::all(), static fn (RoleDefinition $role): bool => $role->name === StartingRoles::EVENTS));
        $this->assertCount(1, $events);

        $access = array_filter($events[0]->gives(), static fn (Permission $permission): bool => $permission->area() === Area::Access);
        $this->assertSame([], array_values($access), 'Whoever manages events chooses an area through the events part\'s own list (EVT-25).');
    }

    public function test_a_permission_at_a_level_is_never_carried_by_name(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new RoleDefinition('Any', AreaLevels::everywhere(Level::None), [Permission::MembersPersonIdentify, Permission::MembersPersonListView]);
    }

    public function test_every_area_is_in_the_table(): void
    {
        $this->assertSame(['members', 'money', 'events', 'certifications', 'access', 'messages', 'reports', 'system'], array_map(static fn (Area $area): string => $area->value, Area::cases()));
    }
}
