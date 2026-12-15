<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Admin;

use App\ApiClient\PermissionKey;
use App\Support\Admin\AdminMenu;
use App\Support\Admin\AdminMenuEntry;
use App\Support\Admin\AdminMenuGroup;
use App\Support\Admin\AdminMenuSection;
use PHPUnit\Framework\TestCase;

/**
 * The admin menu's three behaviours (docs/design.md ADM-22, docs/codingStandards.md Pages): the entries stand in
 * the menu's order, an entry the person may not open is drawn disabled, and the group that holds the page is open.
 */
final class AdminMenuTest extends TestCase
{
    public function test_entries_stand_by_group_then_the_marked_first_then_by_label_case_aside(): void
    {
        $menu = new AdminMenu;
        $menu->add((new AdminMenuEntry('Settings', 'admin.settings'))->in(AdminMenuGroup::SetUp));
        $menu->add((new AdminMenuEntry('Task lists', 'admin.taskLists'))->in(AdminMenuGroup::SetUp));
        $menu->add((new AdminMenuEntry('apps', 'admin.clients'))->in(AdminMenuGroup::Developer));
        $menu->add((new AdminMenuEntry('API keys', 'admin.keys'))->in(AdminMenuGroup::Developer));
        $menu->add((new AdminMenuEntry('Categories', 'admin.categories'))->in(AdminMenuGroup::Programs));
        $menu->add((new AdminMenuEntry('Sessions', 'admin.sessions'))->in(AdminMenuGroup::Programs)->marked());
        $menu->add((new AdminMenuEntry('Programs', 'admin.programs'))->in(AdminMenuGroup::Programs)->marked());
        $menu->add((new AdminMenuEntry('People', 'admin.people'))->in(AdminMenuGroup::Alone));
        $menu->add((new AdminMenuEntry('Home', 'admin.home'))->in(AdminMenuGroup::Alone));
        $menu->add((new AdminMenuEntry('Report 10', 'admin.report10'))->in(AdminMenuGroup::ReportsAndRecords));
        $menu->add((new AdminMenuEntry('Report 9', 'admin.report9'))->in(AdminMenuGroup::ReportsAndRecords));
        $menu->add(new AdminMenuEntry('Later screen', 'admin.later'));

        $this->assertSame(
            ['Home', 'People', 'Programs', 'Sessions', 'Categories', 'Report 10', 'Report 9', 'Settings', 'Task lists', 'API keys', 'apps', 'Later screen'],
            array_map(static fn (AdminMenuEntry $entry): string => $entry->label, $menu->entries()),
            'The alone first, then the groups by heading, the secondary groups below the rule and More last; the marked first in their group; case aside, letter by letter.',
        );
        $this->assertSame([true, true, false], [$menu->entries()[2]->marked, $menu->entries()[3]->marked, $menu->entries()[4]->marked]);
    }

    public function test_an_entry_the_person_may_not_open_is_drawn_disabled_and_one_that_names_no_permission_never(): void
    {
        $menu = new AdminMenu;
        $menu->add((new AdminMenuEntry('Home', 'admin.home'))->in(AdminMenuGroup::Alone));
        $menu->add((new AdminMenuEntry('Jobs', 'admin.jobs', 'listJobQueueItems'))->in(AdminMenuGroup::System));
        $menu->add((new AdminMenuEntry('Log', 'admin.log', 'listLogEntries'))->in(AdminMenuGroup::System));
        $holding = static fn (PermissionKey|string $permission): bool => $permission === 'listLogEntries';

        $sections = $menu->sectionsFor($holding, 'admin.log');

        $this->assertSame([[null, ['Home', false]], ['Sys Settings', ['Jobs', true], ['Log', false]]], self::shape($sections), 'Every entry is drawn; Jobs disabled, Home never.');
        $this->assertSame(['Home', 'Log'], array_map(static fn (AdminMenuEntry $entry): string => $entry->label, $menu->entriesFor($holding)), 'The search offers only what the person may open.');
    }

    public function test_the_group_that_holds_the_page_is_open_and_people_when_none_does(): void
    {
        $menu = new AdminMenu;
        $menu->add((new AdminMenuEntry('Jobs', 'admin.jobs'))->in(AdminMenuGroup::System));
        $menu->add((new AdminMenuEntry('Log', 'admin.log'))->in(AdminMenuGroup::System));
        $menu->add((new AdminMenuEntry('Memberships', 'admin.memberships.index'))->in(AdminMenuGroup::People));
        $menu->add((new AdminMenuEntry('People', 'admin.people.index'))->in(AdminMenuGroup::People));
        $everything = static fn (PermissionKey|string $permission): bool => true;

        $this->assertSame(['Sys Settings'], self::open($menu->sectionsFor($everything, 'admin.jobs.show')), 'A page under an entry opens its group.');
        $this->assertSame(['People'], self::open($menu->sectionsFor($everything, 'admin.home')));
        $this->assertSame(['People'], self::open($menu->sectionsFor($everything, null)));
    }

    /**
     * The sections as their headings and each entry's label with whether it is disabled.
     *
     * @param  list<AdminMenuSection>  $sections  The sections.
     * @return list<array<int, mixed>>
     */
    private static function shape(array $sections): array
    {
        return array_map(static fn (AdminMenuSection $section): array => [
            $section->group?->label(),
            ...array_map(static fn (AdminMenuEntry $entry): array => [$entry->label, $entry->disabled], $section->entries),
        ], $sections);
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
