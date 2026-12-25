<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Admin;

use App\ApiClient\PermissionKey;
use App\Support\Admin\AdminMenu;
use App\Support\Admin\AdminMenuEntry;
use PHPUnit\Framework\TestCase;

/**
 * An entry of the admin menu is offered only to a person who holds its permission.
 */
final class AdminMenuOffersTest extends TestCase
{
    public function test_an_entry_is_offered_only_to_a_person_who_holds_its_permission(): void
    {
        $menu = new AdminMenu;
        $menu->add(new AdminMenuEntry('Home', 'admin.home'));
        $menu->add(new AdminMenuEntry('Roles', 'admin.roles.index', 'listRoles'));
        $menu->add(new AdminMenuEntry('Clients', 'admin.clients.index', 'listClients'));

        $labels = static fn (array $entries): array => array_map(static fn (AdminMenuEntry $entry): string => $entry->label, $entries);
        $holding = static fn (string ...$operations): \Closure => static fn (PermissionKey|string $operation): bool => in_array($operation, $operations, true);

        $this->assertSame(['Home', 'Roles'], $labels($menu->entriesFor($holding('listRoles', 'readCurrentToken'))));
        $this->assertSame(['Home'], $labels($menu->entriesFor($holding())));
        $this->assertSame(['Clients', 'Home', 'Roles'], $labels($menu->entriesFor($holding('listClients', 'listRoles'))));
    }
}
