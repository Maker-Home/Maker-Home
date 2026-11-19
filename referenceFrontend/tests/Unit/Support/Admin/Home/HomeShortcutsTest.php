<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Admin\Home;

use App\ApiClient\PermissionKey;
use App\Support\Admin\Home\HomeShortcut;
use App\Support\Admin\Home\HomeShortcuts;
use PHPUnit\Framework\TestCase;

final class HomeShortcutsTest extends TestCase
{
    public function test_every_shortcut_is_given_by_position_then_label(): void
    {
        $shortcuts = new HomeShortcuts;
        $shortcuts->add(new HomeShortcut('Add an event', 'admin.events.new', 40, PermissionKey::EventsEventManage, 'calendar-event'));
        $shortcuts->add(new HomeShortcut('Find a person', 'admin.people.index', 10, PermissionKey::MembersPersonList, 'search'));
        $shortcuts->add(new HomeShortcut('Another', 'admin.other', 10, PermissionKey::MembersPersonList, 'search'));
        $shortcuts->add(new HomeShortcut('Add a person', 'admin.people.create', 20, PermissionKey::MembersPersonCreate, 'user'));

        $this->assertSame(['Another', 'Find a person', 'Add a person', 'Add an event'], array_map(static fn (HomeShortcut $shortcut): string => $shortcut->label, $shortcuts->all()));
    }

    public function test_two_shortcuts_may_not_open_one_route(): void
    {
        $shortcuts = new HomeShortcuts;
        $shortcuts->add(new HomeShortcut('Find a person', 'admin.people.index', 10, PermissionKey::MembersPersonList, 'search'));

        $this->expectException(\LogicException::class);
        $shortcuts->add(new HomeShortcut('People', 'admin.people.index', 20, PermissionKey::MembersPersonList, 'search'));
    }
}
