<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Admin;

use App\ApiClient\PermissionKey;
use App\Support\Admin\AdminMenu;
use App\Support\Admin\AdminMenuEntry;
use App\Support\Admin\AdminMenuGroup;
use App\Support\Admin\AdminMenuSection;
use PHPUnit\Framework\TestCase;

final class AdminMenuSectionsTest extends TestCase
{
    public function test_a_long_menu_is_drawn_in_groups_in_their_order_with_the_home_alone_first(): void
    {
        $sections = self::longMenu()->sectionsFor(self::everything(), 'admin.home');

        $this->assertSame([
            [null, ['Home']],
            ['People', ['Memberships', 'People']],
            [null, ['Notifications']],
            ['Ops Settings', ['Plans', 'Roles', 'Settings']],
            ['Sys Settings', ['Jobs', 'Log']],
            ['More', ['Later screen', 'Other later screen']],
        ], self::shape($sections));
    }

    public function test_inside_a_group_the_marked_entries_stand_first_then_the_rest_each_by_label_whatever_order_they_were_added_in(): void
    {
        $menu = new AdminMenu;
        foreach (['Settings', 'Plans', 'Roles', 'Task lists'] as $label) {
            $menu->add((new AdminMenuEntry($label, 'admin.'.strtolower($label)))->in(AdminMenuGroup::SetUp));
        }
        foreach (['Closures', 'Sessions', 'Categories', 'Programs', 'Demand'] as $position => $label) {
            $entry = (new AdminMenuEntry($label, 'admin.programs'.$position))->in(AdminMenuGroup::Programs);
            $menu->add(in_array($label, ['Programs', 'Sessions'], true) ? $entry->marked() : $entry);
        }

        $this->assertSame([
            ['Programs', ['Programs', 'Sessions', 'Categories', 'Closures', 'Demand']],
            ['Ops Settings', ['Plans', 'Roles', 'Settings', 'Task lists']],
        ], self::shape($menu->sectionsFor(self::everything(), null)));
    }

    public function test_the_group_that_holds_the_page_is_open_and_no_other(): void
    {
        $sections = self::longMenu()->sectionsFor(self::everything(), 'admin.roles.index');

        $this->assertSame(['Ops Settings'], self::open($sections));
    }

    public function test_a_page_under_an_entry_opens_its_group(): void
    {
        $menu = self::longMenu();

        $this->assertSame(['Sys Settings'], self::open($menu->sectionsFor(self::everything(), 'admin.jobs.show')));
        $this->assertSame(['Ops Settings'], self::open($menu->sectionsFor(self::everything(), 'admin.roles.show')));
        $this->assertSame(['People'], self::open($menu->sectionsFor(self::everything(), 'admin.people.memberships.create')));
    }

    public function test_on_a_page_no_group_holds_people_is_open(): void
    {
        $menu = self::longMenu();

        $this->assertSame(['People'], self::open($menu->sectionsFor(self::everything(), 'admin.home')));
        $this->assertSame(['People'], self::open($menu->sectionsFor(self::everything(), 'admin.signInSessions.reset')));
        $this->assertSame(['People'], self::open($menu->sectionsFor(self::everything(), null)));
        $this->assertSame(['People'], self::open($menu->sectionsFor(self::everything(), 'admin.notifications')), 'A group left with one entry holds no heading to open.');
    }

    public function test_a_group_of_one_entry_is_drawn_as_the_entry_alone(): void
    {
        $sections = self::longMenu()->sectionsFor(self::everything(), 'admin.notifications');

        $this->assertSame([null, ['Notifications']], self::shape($sections)[2]);
        $this->assertFalse($sections[2]->open);
    }

    public function test_a_person_with_one_narrow_permission_is_drawn_every_entry_in_its_group_and_those_not_theirs_disabled(): void
    {
        $holding = static fn (PermissionKey|string $permission): bool => $permission === 'listLogEntries';

        $sections = self::longMenu()->sectionsFor($holding, 'admin.log');

        $this->assertSame(self::shape(self::longMenu()->sectionsFor(self::everything(), 'admin.log')), self::shape($sections), 'Every entry is drawn, in its group.');
        $this->assertSame(['Sys Settings'], self::open($sections));
        $this->assertSame(['Memberships', 'People', 'Notifications', 'Plans', 'Roles', 'Settings', 'Jobs', 'Later screen', 'Other later screen'], self::disabled($sections));
    }

    public function test_an_entry_that_names_no_permission_is_never_disabled(): void
    {
        $sections = self::longMenu()->sectionsFor(static fn (PermissionKey|string $permission): bool => false, null);

        $this->assertSame(self::shape(self::longMenu()->sectionsFor(self::everything(), null)), self::shape($sections), 'Every entry is drawn.');
        $this->assertSame(['Memberships', 'People', 'Notifications', 'Plans', 'Roles', 'Settings', 'Jobs', 'Log', 'Later screen', 'Other later screen'], self::disabled($sections), 'All but Home, which names no permission.');
    }

    public function test_an_entry_names_its_group_and_one_that_names_none_falls_under_more(): void
    {
        $entry = new AdminMenuEntry('Jobs', 'admin.jobs', 'listJobQueueItems');
        $grouped = $entry->in(AdminMenuGroup::System);

        $this->assertNull($entry->group);
        $this->assertSame(AdminMenuGroup::More, $entry->shownIn());
        $this->assertSame(AdminMenuGroup::System, $grouped->shownIn());
        $this->assertSame(['listJobQueueItems'], $grouped->operations);
        $this->assertSame(['Jobs', 'admin.jobs', false], [$grouped->label, $grouped->routeName, $grouped->marked]);
        $this->assertTrue($grouped->marked()->marked);
    }

    public function test_an_entry_holds_its_own_route_and_the_pages_under_it_and_no_other(): void
    {
        $people = new AdminMenuEntry('People', 'admin.people.index');
        $webhooks = new AdminMenuEntry('Outgoing webhooks', 'admin.webhooks');

        $this->assertTrue($people->holdsRoute('admin.people.index'));
        $this->assertTrue($people->holdsRoute('admin.people.show'));
        $this->assertFalse($people->holdsRoute('admin.peopleElsewhere'));
        $this->assertTrue($webhooks->holdsRoute('admin.webhooks.show'));
        $this->assertFalse($webhooks->holdsRoute('admin.webhookDeliveries'));
        $this->assertFalse($webhooks->holdsRoute('admin.webhookDeliveries.show'));
    }

    public function test_the_groups_stand_by_their_heading_with_the_alone_first_and_the_secondary_groups_then_more_last(): void
    {
        $ordered = AdminMenuGroup::cases();
        usort($ordered, static fn (AdminMenuGroup $first, AdminMenuGroup $second): int => $first->order() <=> $second->order());

        $this->assertSame(
            [null, 'Access', 'Billing', 'Communications', 'Financials', 'People', 'Programs', 'Reports', 'Ops Settings', 'Sys Settings', 'Developer', 'More'],
            array_map(static fn (AdminMenuGroup $group): ?string => $group->label(), $ordered),
        );
        $this->assertSame(range(0, count(AdminMenuGroup::cases()) - 1), array_map(static fn (AdminMenuGroup $group): int => $group->order(), $ordered));
        $this->assertSame('Reports', AdminMenuGroup::ReportsAndRecords->label());
        $this->assertSame([AdminMenuGroup::People], array_values(array_filter(AdminMenuGroup::cases(), static fn (AdminMenuGroup $group): bool => $group->opensByDefault())));
    }

    /**
     * A menu as long as an admin's who may see most screens: eleven entries: the home, four groups, and two that name no group.
     */
    private static function longMenu(): AdminMenu
    {
        $menu = new AdminMenu;
        $menu->add((new AdminMenuEntry('Home', 'admin.home'))->in(AdminMenuGroup::Alone));
        $menu->add((new AdminMenuEntry('Log', 'admin.log', 'listLogEntries'))->in(AdminMenuGroup::System));
        $menu->add((new AdminMenuEntry('Jobs', 'admin.jobs', 'listJobQueueItems'))->in(AdminMenuGroup::System));
        $menu->add((new AdminMenuEntry('Memberships', 'admin.memberships.index', 'listMemberships'))->in(AdminMenuGroup::People));
        $menu->add((new AdminMenuEntry('People', 'admin.people.index', 'listPeople'))->in(AdminMenuGroup::People));
        $menu->add((new AdminMenuEntry('Notifications', 'admin.notifications', 'listNotifications'))->in(AdminMenuGroup::ReportsAndRecords));
        $menu->add((new AdminMenuEntry('Plans', 'admin.plans.index', 'createPlan'))->in(AdminMenuGroup::SetUp));
        $menu->add((new AdminMenuEntry('Roles', 'admin.roles.index', 'listRoleGrants', 'readCurrentToken'))->in(AdminMenuGroup::SetUp));
        $menu->add((new AdminMenuEntry('Settings', 'admin.settings', 'readPaymentSettings'))->in(AdminMenuGroup::SetUp));
        $menu->add(new AdminMenuEntry('Later screen', 'admin.later', 'listPlugins'));
        $menu->add(new AdminMenuEntry('Other later screen', 'admin.otherLater', 'listPlugins'));

        return $menu;
    }

    /**
     * A person who holds every permission.
     *
     * @return \Closure(PermissionKey|string): bool
     */
    private static function everything(): \Closure
    {
        return static fn (PermissionKey|string $permission): bool => true;
    }

    /**
     * The sections as their headings and their entries' labels.
     *
     * @param  list<AdminMenuSection>  $sections  The sections.
     * @return list<array{0: ?string, 1: list<string>}>
     */
    private static function shape(array $sections): array
    {
        return array_map(static fn (AdminMenuSection $section): array => [
            $section->group?->label(),
            array_map(static fn (AdminMenuEntry $entry): string => $entry->label, $section->entries),
        ], $sections);
    }

    /**
     * The labels of the entries drawn disabled, in the menu's order.
     *
     * @param  list<AdminMenuSection>  $sections  The sections.
     * @return list<string>
     */
    private static function disabled(array $sections): array
    {
        $labels = [];
        foreach ($sections as $section) {
            foreach ($section->entries as $entry) {
                if ($entry->disabled) {
                    $labels[] = $entry->label;
                }
            }
        }

        return $labels;
    }

    /**
     * The headings of the sections drawn open.
     *
     * @param  list<AdminMenuSection>  $sections  The sections.
     * @return list<?string>
     */
    private static function open(array $sections): array
    {
        return array_values(array_map(
            static fn (AdminMenuSection $section): ?string => $section->group?->label(),
            array_filter($sections, static fn (AdminMenuSection $section): bool => $section->open),
        ));
    }
}
