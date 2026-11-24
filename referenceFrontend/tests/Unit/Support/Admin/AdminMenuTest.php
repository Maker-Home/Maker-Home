<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Admin;

use App\ApiClient\PermissionKey;
use App\Support\Admin\AdminMenu;
use App\Support\Admin\AdminMenuEntry;
use PHPUnit\Framework\TestCase;

final class AdminMenuTest extends TestCase
{
    public function test_entries_stand_by_position_and_then_by_label(): void
    {
        $menu = new AdminMenu;
        $menu->add(new AdminMenuEntry('Settings', 'admin.settings', 90));
        $menu->add(new AdminMenuEntry('Queues', 'admin.queues', 10));
        $menu->add(new AdminMenuEntry('People', 'admin.people', 10));
        $menu->add(new AdminMenuEntry('Home', 'admin.home', 0));

        $this->assertSame(['Home', 'People', 'Queues', 'Settings'], array_map(static fn (AdminMenuEntry $entry): string => $entry->label, $menu->entries()));
    }

    public function test_an_empty_menu_has_no_entries(): void
    {
        $this->assertSame([], (new AdminMenu)->entries());
    }

    public function test_two_entries_may_not_open_one_route(): void
    {
        $menu = new AdminMenu;
        $menu->add(new AdminMenuEntry('Queues', 'admin.queues', 10));

        $this->expectException(\LogicException::class);
        $menu->add(new AdminMenuEntry('Queues again', 'admin.queues', 20));
    }

    public function test_a_person_is_offered_an_entry_only_when_they_hold_its_permission(): void
    {
        $menu = new AdminMenu;
        $menu->add(new AdminMenuEntry('Home', 'admin.home', 0));
        $menu->add(new AdminMenuEntry('Settings', 'admin.settings', 70, PermissionKey::SystemSettingView));
        $menu->add(new AdminMenuEntry('Jobs', 'admin.jobs', 71, PermissionKey::SystemJobView));
        $asked = [];

        $offered = $menu->entriesFor(static function (PermissionKey $permission) use (&$asked): bool {
            $asked[] = $permission;

            return $permission === PermissionKey::SystemJobView;
        });

        $this->assertSame(['Home', 'Jobs'], array_map(static fn (AdminMenuEntry $entry): string => $entry->label, $offered));
        $this->assertSame([PermissionKey::SystemSettingView, PermissionKey::SystemJobView, PermissionKey::SystemScheduledJobView], $asked, 'Only an entry that names a permission is asked about.');
    }

    public function test_a_person_is_offered_the_entries_that_ask_nothing_and_those_whose_permission_they_hold(): void
    {
        $menu = new AdminMenu;
        $menu->add(new AdminMenuEntry('Home', 'admin.home', 0));
        $menu->add(new AdminMenuEntry('Plugins', 'admin.plugins', 70, PermissionKey::SystemPluginView));
        $menu->add(new AdminMenuEntry('Imports', 'admin.imports', 78, PermissionKey::SystemImportRunView));

        $offered = $menu->entriesFor(static fn (PermissionKey $permission): bool => $permission === PermissionKey::SystemImportRunView);

        $this->assertSame(['Home', 'Imports'], array_map(static fn (AdminMenuEntry $entry): string => $entry->label, $offered));
        $this->assertSame(['Home'], array_map(static fn (AdminMenuEntry $entry): string => $entry->label, $menu->entriesFor(static fn (PermissionKey $permission): bool => false)));
    }
}
