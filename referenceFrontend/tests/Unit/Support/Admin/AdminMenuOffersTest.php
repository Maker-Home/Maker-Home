<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Admin;

use App\ApiClient\PermissionKey;
use App\Support\Admin\AdminMenu;
use App\Support\Admin\AdminMenuEntry;
use PHPUnit\Framework\TestCase;

final class AdminMenuOffersTest extends TestCase
{
    public function test_an_entry_is_offered_only_to_a_person_who_holds_its_permission(): void
    {
        $menu = new AdminMenu;
        $menu->add(new AdminMenuEntry('Home', 'admin.home', 0));
        $menu->add(new AdminMenuEntry('Roles', 'admin.roles.index', 60, PermissionKey::SystemRoleView, PermissionKey::SystemRoleMineView));
        $menu->add(new AdminMenuEntry('Clients', 'admin.clients.index', 64, PermissionKey::SystemClientView));

        $labels = static fn (array $entries): array => array_map(static fn (AdminMenuEntry $entry): string => $entry->label, $entries);
        $holding = static fn (string ...$keys): \Closure => static fn (PermissionKey $permission): bool => in_array($permission->value, $keys, true);

        $this->assertSame(['Home', 'Roles'], $labels($menu->entriesFor($holding('system.role.view', 'system.role.mine.view', 'members.signIn.own'))));
        $this->assertSame(['Home'], $labels($menu->entriesFor($holding())));
        $this->assertSame(['Home', 'Roles', 'Clients'], $labels($menu->entriesFor($holding('system.client.view', 'system.role.view', 'system.role.mine.view'))));
    }
}
