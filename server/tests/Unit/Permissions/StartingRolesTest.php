<?php

declare(strict_types=1);

namespace Tests\Unit\Permissions;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Permission;
use App\Support\Permissions\GrantedPermissions;
use App\Support\Permissions\RoleDefinition;
use App\Support\Permissions\StartingRoles;
use PHPUnit\Framework\TestCase;

/**
 * The starting roles (docs/design.md PRM-3, D175, R59): only the treasurer's role and the system admin able to
 * create a plan and to raise an invoice by hand, the system admin given every permission (D295), and no role
 * holding a mine key. Each role's cells and ticks are held by the permission grid's test.
 */
final class StartingRolesTest extends TestCase
{
    public function test_only_the_system_admin_and_the_treasurer_s_role_create_and_change_a_plan(): void
    {
        $granting = [];
        foreach (StartingRoles::all() as $role) {
            if (in_array(Permission::MembersPlanCreate, $role->listGrantedPermissions(), true)) {
                $granting[] = $role->name;
            }
        }

        $this->assertSame(['System admin', 'Treasurer'], $granting);
    }

    public function test_only_the_system_admin_and_the_treasurer_s_role_raise_an_invoice_by_hand(): void
    {
        $granting = [];
        foreach (StartingRoles::all() as $role) {
            if (in_array(Permission::MoneyInvoiceCreate, $role->listGrantedPermissions(), true)) {
                $granting[] = $role->name;
            }
        }

        $this->assertSame(['System admin', 'Treasurer'], $granting, 'Every line raised by hand carries a typed amount (PAY-19).');
    }

    public function test_the_system_admin_has_every_permission_a_role_can_give(): void
    {
        $admin = StartingRoles::systemAdmin();

        $this->assertSame(GrantedPermissions::listGrantableToRoles(), $admin->listGrantedPermissions());
        $this->assertSame([Permission::SystemGlobalAdmin, Permission::SystemCallerAddressState, Permission::SystemSignInPass], $admin->permissions, 'It holds All permissions and the two marks of a frontend\'s key, and nothing listed beside them.');
    }

    public function test_only_the_system_admin_gives_roles(): void
    {
        $this->assertSame(StartingRoles::SYSTEM_ADMIN, StartingRoles::systemAdmin()->name);
        foreach (StartingRoles::all() as $role) {
            $this->assertSame($role->name === StartingRoles::SYSTEM_ADMIN, in_array(Permission::SystemGlobalAdmin, $role->listGrantedPermissions(), true), $role->name);
        }
    }

    public function test_the_events_role_gives_no_permission_of_access(): void
    {
        $sessions = array_values(array_filter(StartingRoles::all(), static fn (RoleDefinition $role): bool => $role->name === StartingRoles::EVENTS));
        $this->assertCount(1, $sessions);

        $access = array_filter($sessions[0]->listGrantedPermissions(), static fn (Permission $permission): bool => $permission->area() === Area::Access);
        $this->assertSame([], array_values($access), 'Whoever manages events chooses an area through the events part\'s own list (EVT-25).');
    }

    public function test_a_role_never_holds_a_mine_key(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new RoleDefinition('Any', [Permission::SystemRoleMineView]);
    }
}
