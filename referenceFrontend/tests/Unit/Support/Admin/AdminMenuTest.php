<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Admin;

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
}
