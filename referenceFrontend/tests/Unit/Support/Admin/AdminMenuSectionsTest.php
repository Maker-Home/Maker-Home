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
            ['People', ['People', 'Memberships']],
            [null, ['Notifications']],
            ['Ops Settings', ['Plans', 'Roles', 'Settings']],
            ['Sys Settings', ['Jobs', 'Log']],
            ['More', ['Later screen', 'Other later screen']],
        ], self::shape($sections));
    }

    public function test_inside_a_group_entries_stand_by_position_whatever_order_they_were_added_in(): void
    {
        $menu = new AdminMenu;
        foreach (['Settings' => 90, 'Plans' => 10, 'Roles' => 50, 'Queues' => 50] as $label => $position) {
            $menu->add((new AdminMenuEntry($label, 'admin.'.strtolower($label), $position))->in(AdminMenuGroup::SetUp));
        }
        foreach (['Jobs', 'Log', 'Backups', 'Rate limits', 'Imports'] as $position => $label) {
            $menu->add((new AdminMenuEntry($label, 'admin.system'.$position, $position))->in(AdminMenuGroup::System));
        }

        $this->assertSame([
            ['Ops Settings', ['Plans', 'Queues', 'Roles', 'Settings']],
            ['Sys Settings', ['Jobs', 'Log', 'Backups', 'Rate limits', 'Imports']],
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
        $this->assertSame(['People'], self::open($menu->sectionsFor(self::everything(), 'admin.sessions.index')));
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
        $holding = static fn (PermissionKey $permission): bool => $permission === PermissionKey::SystemLogEntryView;

        $sections = self::longMenu()->sectionsFor($holding, 'admin.log');

        $this->assertSame(self::shape(self::longMenu()->sectionsFor(self::everything(), 'admin.log')), self::shape($sections), 'Every entry is drawn, in its group.');
        $this->assertSame(['Sys Settings'], self::open($sections));
        $this->assertSame(['People', 'Memberships', 'Notifications', 'Plans', 'Roles', 'Settings', 'Jobs', 'Later screen', 'Other later screen'], self::disabled($sections));
    }

    public function test_an_entry_that_names_no_permission_is_never_disabled(): void
    {
        $sections = self::longMenu()->sectionsFor(static fn (PermissionKey $permission): bool => false, null);

        $this->assertSame(self::shape(self::longMenu()->sectionsFor(self::everything(), null)), self::shape($sections), 'Every entry is drawn.');
        $this->assertSame(['People', 'Memberships', 'Notifications', 'Plans', 'Roles', 'Settings', 'Jobs', 'Log', 'Later screen', 'Other later screen'], self::disabled($sections), 'All but Home, which names no permission.');
    }

    public function test_an_entry_names_its_group_and_one_that_names_none_falls_under_more(): void
    {
        $entry = new AdminMenuEntry('Jobs', 'admin.jobs', 1, PermissionKey::SystemJobView);
        $grouped = $entry->in(AdminMenuGroup::System);

        $this->assertNull($entry->group);
        $this->assertSame(AdminMenuGroup::More, $entry->shownIn());
        $this->assertSame(AdminMenuGroup::System, $grouped->shownIn());
        $this->assertSame([PermissionKey::SystemJobView, PermissionKey::SystemScheduledJobView], $grouped->permissions);
        $this->assertSame(['Jobs', 'admin.jobs', 1], [$grouped->label, $grouped->routeName, $grouped->position]);
    }

    public function test_an_entry_holds_its_own_route_and_the_pages_under_it_and_no_other(): void
    {
        $people = new AdminMenuEntry('People', 'admin.people.index', 1);
        $webhooks = new AdminMenuEntry('Outgoing webhooks', 'admin.webhooks', 1);

        $this->assertTrue($people->holdsRoute('admin.people.index'));
        $this->assertTrue($people->holdsRoute('admin.people.show'));
        $this->assertFalse($people->holdsRoute('admin.peopleElsewhere'));
        $this->assertTrue($webhooks->holdsRoute('admin.webhooks.show'));
        $this->assertFalse($webhooks->holdsRoute('admin.webhookDeliveries'));
        $this->assertFalse($webhooks->holdsRoute('admin.webhookDeliveries.show'));
    }

    public function test_the_groups_stand_in_their_order_with_the_alone_first_and_more_last(): void
    {
        $this->assertSame(AdminMenuGroup::cases(), array_values(array_filter(AdminMenuGroup::cases(), static fn (AdminMenuGroup $group): bool => $group->order() >= 0)));
        $this->assertSame(0, AdminMenuGroup::Alone->order());
        $this->assertSame(count(AdminMenuGroup::cases()) - 1, AdminMenuGroup::More->order());
        $this->assertLessThan(AdminMenuGroup::SetUp->order(), AdminMenuGroup::People->order());
        $this->assertNull(AdminMenuGroup::Alone->label());
        $this->assertSame('Reports', AdminMenuGroup::ReportsAndRecords->label());
        $this->assertSame([AdminMenuGroup::People], array_values(array_filter(AdminMenuGroup::cases(), static fn (AdminMenuGroup $group): bool => $group->opensByDefault())));
    }

    /**
     * A menu as long as an admin's who may see most screens: eleven entries: the home, four groups, and two that name no group.
     */
    private static function longMenu(): AdminMenu
    {
        $menu = new AdminMenu;
        $menu->add((new AdminMenuEntry('Home', 'admin.home', 0))->in(AdminMenuGroup::Alone));
        $menu->add((new AdminMenuEntry('Log', 'admin.log', 81, PermissionKey::SystemLogEntryView))->in(AdminMenuGroup::System));
        $menu->add((new AdminMenuEntry('Jobs', 'admin.jobs', 80, PermissionKey::SystemJobView))->in(AdminMenuGroup::System));
        $menu->add((new AdminMenuEntry('Memberships', 'admin.memberships.index', 30, PermissionKey::MembersMembershipList))->in(AdminMenuGroup::People));
        $menu->add((new AdminMenuEntry('People', 'admin.people.index', 20, PermissionKey::MembersPersonList))->in(AdminMenuGroup::People));
        $menu->add((new AdminMenuEntry('Notifications', 'admin.notifications', 50, PermissionKey::MessagesNotificationView))->in(AdminMenuGroup::ReportsAndRecords));
        $menu->add((new AdminMenuEntry('Plans', 'admin.plans.index', 31, PermissionKey::MembersPlanView))->in(AdminMenuGroup::SetUp));
        $menu->add((new AdminMenuEntry('Roles', 'admin.roles.index', 60, PermissionKey::SystemRoleView, PermissionKey::SystemRoleMineView))->in(AdminMenuGroup::SetUp));
        $menu->add((new AdminMenuEntry('Settings', 'admin.settings', 70, PermissionKey::SystemSettingView))->in(AdminMenuGroup::SetUp));
        $menu->add(new AdminMenuEntry('Later screen', 'admin.later', 1, PermissionKey::SystemPluginView));
        $menu->add(new AdminMenuEntry('Other later screen', 'admin.otherLater', 2, PermissionKey::SystemPluginView));

        return $menu;
    }

    /**
     * A person who holds every permission.
     *
     * @return \Closure(PermissionKey): bool
     */
    private static function everything(): \Closure
    {
        return static fn (PermissionKey $permission): bool => true;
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
