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

    public function test_each_group_holds_its_entries_in_alphabetical_order(): void
    {
        $in = fn (AdminMenuGroup $group): array => array_map(static fn (AdminMenuEntry $entry): string => $entry->label, array_values(array_filter($this->app->make(AdminMenu::class)->entries(), static fn (AdminMenuEntry $entry): bool => $entry->shownIn() === $group)));

        $this->assertSame(['Affiliations', 'Discount codes', 'Documents', 'Hardware', 'Plans', 'Profile fields', 'Roles', 'Settings', 'Store', 'Task lists', 'Tax rates', 'Units', 'Violation types'], $in(AdminMenuGroup::SetUp));
        $this->assertSame(['Backups', 'Feedback', 'Jobs', 'Limits and blocks', 'Plugins', 'Search', 'System log', 'System status'], $in(AdminMenuGroup::System));
        $this->assertSame(['API documentation', 'API keys', 'Apps', 'Frontend components', 'Personal access tokens', 'Plugin interfaces', 'Webhooks'], $in(AdminMenuGroup::Developer));
        $this->assertSame(['Accounting postings', 'Billing', 'Billing switch', 'Disputes', 'Invoices', 'Payment settings', 'Payments', 'Referrals', 'Reimbursements', 'Shadow billing'], $in(AdminMenuGroup::Money));
        $this->assertSame(['Access record', 'Areas', 'Certifications', 'Tools', "Who's here"], $in(AdminMenuGroup::Access));
        $this->assertSame(['Announcements', 'Broadcasts', 'Directory sync', 'Mailing lists', 'Messages', 'Notifications'], $in(AdminMenuGroup::Communications));
        $this->assertSame(['Audit trail', 'Reports', 'Violations'], $in(AdminMenuGroup::ReportsAndRecords));
        $this->assertSame([], $in(AdminMenuGroup::People), 'People stands alone, and its group holds nothing.');
    }

    public function test_the_entries_of_today_stand_in_the_groups_of_the_map(): void
    {
        $groups = [];
        foreach ($this->app->make(AdminMenu::class)->entries() as $entry) {
            $groups[$entry->label] = $entry->shownIn();
        }
        $map = array_merge(
            array_fill_keys(['Home', 'People'], AdminMenuGroup::Alone),
            array_fill_keys(['Sessions', 'Categories', 'Programs', 'Demand', 'Reviews', 'Instructor pay', 'No-shows', 'Closures', 'Session settings'], AdminMenuGroup::Programs),
            array_fill_keys(['Invoices', 'Payments', 'Disputes', 'Reimbursements', 'Referrals', 'Billing', 'Billing switch', 'Shadow billing', 'Accounting postings', 'Payment settings'], AdminMenuGroup::Money),
            array_fill_keys(['Access record', "Who's here", 'Tools', 'Areas', 'Certifications'], AdminMenuGroup::Access),
            array_fill_keys(['Notifications', 'Messages', 'Mailing lists', 'Broadcasts', 'Announcements', 'Directory sync'], AdminMenuGroup::Communications),
            array_fill_keys(['Reports', 'Audit trail', 'Violations'], AdminMenuGroup::ReportsAndRecords),
            array_fill_keys(['Plans', 'Store', 'Units', 'Discount codes', 'Tax rates', 'Profile fields', 'Affiliations', 'Violation types', 'Documents', 'Hardware', 'Roles', 'Task lists', 'Settings'], AdminMenuGroup::SetUp),
            array_fill_keys(['Plugins', 'Jobs', 'System status', 'System log', 'Backups', 'Limits and blocks', 'Search', 'Feedback'], AdminMenuGroup::System),
            array_fill_keys(['API documentation', 'Plugin interfaces', 'API keys', 'Apps', 'Webhooks', 'Personal access tokens', 'Frontend components'], AdminMenuGroup::Developer),
        );
        ksort($map);
        ksort($groups);

        $this->assertSame($map, $groups, 'Daily work first, then what the organization sets up, then what the people who run the software set up.');
        foreach (['Add a program', 'Payments board', 'Billing runs', 'Upcoming renewals', 'Webhook deliveries', 'Incoming webhooks', 'Public checkout', 'Imports', 'Rooms', 'Shops', 'Readers', 'Sign-in sessions'] as $label) {
            $this->assertArrayNotHasKey($label, $groups, "{$label} is reached from a page, not from the menu.");
        }
    }

    public function test_the_group_programs_marks_programs_and_sessions_first_then_holds_the_rest_in_alphabetical_order(): void
    {
        $entries = array_values(array_filter(
            $this->app->make(AdminMenu::class)->entries(),
            static fn (AdminMenuEntry $entry): bool => $entry->group === AdminMenuGroup::Programs,
        ));

        $this->assertSame(['Programs', 'Sessions', 'Categories', 'Closures', 'Demand', 'Instructor pay', 'No-shows', 'Reviews', 'Session settings'], array_map(static fn (AdminMenuEntry $entry): string => $entry->label, $entries));
        $this->assertSame(['Programs', 'Sessions'], array_values(array_map(
            static fn (AdminMenuEntry $entry): string => $entry->label,
            array_filter($this->app->make(AdminMenu::class)->entries(), static fn (AdminMenuEntry $entry): bool => $entry->marked),
        )), 'Programs marks Programs and Sessions, and no other group marks any entry.');
    }
}
