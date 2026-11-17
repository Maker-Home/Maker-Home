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

    public function test_the_people_group_holds_the_list_of_people_the_plans_and_the_agreements_and_no_page_for_one_act(): void
    {
        $people = array_values(array_filter($this->app->make(AdminMenu::class)->entries(), static fn (AdminMenuEntry $entry): bool => $entry->shownIn() === AdminMenuGroup::People));
        usort($people, static fn (AdminMenuEntry $one, AdminMenuEntry $other): int => $one->position <=> $other->position);

        $this->assertSame(['People', 'Plans', 'Agreements'], array_map(static fn (AdminMenuEntry $entry): string => $entry->label, $people), 'Memberships have no list of their own, and resetting a second factor is done on the person\'s page.');
    }

    public function test_the_entries_of_today_stand_in_the_groups_of_the_map(): void
    {
        $groups = [];
        foreach ($this->app->make(AdminMenu::class)->entries() as $entry) {
            $groups[$entry->label] = $entry->shownIn();
        }

        $this->assertSame(AdminMenuGroup::Alone, $groups['Home']);
        $this->assertSame(AdminMenuGroup::People, $groups['People']);
        $this->assertSame(AdminMenuGroup::People, $groups['Plans'], 'The plans stand beside the people.');
        $this->assertSame(AdminMenuGroup::People, $groups['Agreements'], 'What people sign stands beside the people.');
        $this->assertSame(AdminMenuGroup::MessagesAndPages, $groups['Notifications']);
        $this->assertSame(AdminMenuGroup::MessagesAndPages, $groups['Pages'], 'The pages stand beside the notifications.');
        $this->assertSame(AdminMenuGroup::ReportsAndRecords, $groups['Audit trail']);
        $this->assertSame(AdminMenuGroup::ReportsAndRecords, $groups['Reports']);
        $this->assertSame(AdminMenuGroup::SetUp, $groups['Needs attention']);
        $this->assertSame(AdminMenuGroup::Connections, $groups['Plugins']);
        $this->assertSame(AdminMenuGroup::Connections, $groups['API documentation'], 'The API documentation stands beside the API keys.');
        $this->assertArrayNotHasKey('Imports', $groups, 'The imports stand on their plugin\'s page.');
        $this->assertSame(AdminMenuGroup::System, $groups['Limits and blocks']);
        $this->assertSame(AdminMenuGroup::System, $groups['Public checkout'], 'Pausing public checkout stands beside the limits.');
        $this->assertSame(AdminMenuGroup::Events, $groups['Events']);
        $this->assertArrayNotHasKey('Rooms', $groups, 'A room is an area.');
        $this->assertSame(AdminMenuGroup::Courses, $groups['All courses']);
        $this->assertSame(AdminMenuGroup::Courses, $groups['Add a course']);
        $this->assertSame(AdminMenuGroup::Access, $groups['Hardware']);
        $this->assertArrayNotHasKey('Shops', $groups, 'A shop is an area.');
        foreach (['Tools', 'Areas', 'Access record'] as $label) {
            $this->assertSame(AdminMenuGroup::Access, $groups[$label], "{$label} stand beside the hardware.");
        }
        $this->assertArrayNotHasKey('Readers', $groups, 'The Hardware page stands in place of the readers.');
        $this->assertSame(AdminMenuGroup::System, $groups['Search'], 'How search stands is the system\'s.');
        foreach (['Invoices', 'Payments', 'Disputes', 'Payments board', 'Billing runs', 'Upcoming renewals', 'Discount codes', 'Tax rates', 'Payment method requests'] as $label) {
            $this->assertSame(AdminMenuGroup::Money, $groups[$label], "{$label} stand in the money group.");
        }
        $this->assertSame(AdminMenuGroup::SetUp, $groups['Services'], 'The services stand where what is offered is set up.');
        $this->assertSame(AdminMenuGroup::BillingSwitch, $groups['Shadow billing'], 'Shadow billing stands in the group of the switch.');
        $this->assertCount(43, $groups, 'Today\'s entries but the person\'s own sign-in sessions, the memberships, the second factor resets and the imports.');
        $this->assertArrayNotHasKey('Sign-in sessions', $groups, 'The person\'s own sessions are reached from the account menu.');
        $this->assertSame(['Home'], array_map(static fn (AdminMenuEntry $entry): string => $entry->label, array_values(array_filter(
            $this->app->make(AdminMenu::class)->entries(),
            static fn (AdminMenuEntry $entry): bool => $entry->group === AdminMenuGroup::Alone,
        ))));
    }

    public function test_the_group_events_holds_its_two_entries_in_order_and_courses_is_a_group_of_its_own_after_it(): void
    {
        $this->assertSame(AdminMenuGroup::Events->order() + 1, AdminMenuGroup::Courses->order());
        $this->assertSame(['All courses', 'Add a course'], array_map(static fn (AdminMenuEntry $entry): string => $entry->label, array_values(array_filter(
            $this->app->make(AdminMenu::class)->entries(),
            static fn (AdminMenuEntry $entry): bool => $entry->group === AdminMenuGroup::Courses,
        ))));
        $this->assertSame(['Events', 'Event categories'], array_map(static fn (AdminMenuEntry $entry): string => $entry->label, array_values(array_filter(
            $this->app->make(AdminMenu::class)->entries(),
            static fn (AdminMenuEntry $entry): bool => $entry->group === AdminMenuGroup::Events,
        ))));
    }
}
