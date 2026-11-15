<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Support\Admin\AdminMenu;
use App\Support\Admin\AdminMenuEntry;
use App\Support\Admin\AdminMenuGroup;
use Tests\TestCase;

/**
 * The admin menu as the application builds it: every entry a part adds names its group, so none falls
 * under More, and the home stands alone first.
 */
final class MenuGroupsTest extends TestCase
{
    public function test_every_entry_of_the_admin_menu_names_its_group(): void
    {
        $entries = $this->app->make(AdminMenu::class)->entries();

        $this->assertNotEmpty($entries);
        foreach ($entries as $entry) {
            $this->assertNotNull($entry->group, "The admin menu entry {$entry->label} names its group.");
            $this->assertNotSame(AdminMenuGroup::More, $entry->group, "The admin menu entry {$entry->label} names a group of its own, not More.");
        }
    }

    public function test_the_entries_of_today_stand_in_the_groups_of_the_map(): void
    {
        $groups = [];
        foreach ($this->app->make(AdminMenu::class)->entries() as $entry) {
            $groups[$entry->label] = $entry->shownIn();
        }

        $this->assertSame(AdminMenuGroup::Alone, $groups['Home']);
        $this->assertSame(AdminMenuGroup::People, $groups['Reset a second factor']);
        $this->assertSame(AdminMenuGroup::People, $groups['Plans'], 'The plans stand beside the memberships.');
        $this->assertSame(AdminMenuGroup::MessagesAndPages, $groups['Notifications']);
        $this->assertSame(AdminMenuGroup::ReportsAndRecords, $groups['Audit trail']);
        $this->assertSame(AdminMenuGroup::SetUp, $groups['Queues']);
        $this->assertSame(AdminMenuGroup::Connections, $groups['Imports']);
        $this->assertSame(AdminMenuGroup::System, $groups['Limits and blocks']);
        $this->assertSame(AdminMenuGroup::Events, $groups['Events']);
        $this->assertSame(AdminMenuGroup::Events, $groups['Rooms']);
        $this->assertSame(AdminMenuGroup::Events, $groups['Courses']);
        $this->assertCount(25, $groups, 'Today\'s entries but the person\'s own sign-in sessions.');
        $this->assertArrayNotHasKey('Sign-in sessions', $groups, 'The person\'s own sessions are reached from the account menu.');
        $this->assertSame(['Home'], array_map(static fn (AdminMenuEntry $entry): string => $entry->label, array_values(array_filter(
            $this->app->make(AdminMenu::class)->entries(),
            static fn (AdminMenuEntry $entry): bool => $entry->group === AdminMenuGroup::Alone,
        ))));
    }

    public function test_the_group_events_holds_its_four_entries_in_order(): void
    {
        $this->assertSame(['Events', 'Courses', 'Rooms', 'Event categories'], array_map(static fn (AdminMenuEntry $entry): string => $entry->label, array_values(array_filter(
            $this->app->make(AdminMenu::class)->entries(),
            static fn (AdminMenuEntry $entry): bool => $entry->group === AdminMenuGroup::Events,
        ))));
    }
}
