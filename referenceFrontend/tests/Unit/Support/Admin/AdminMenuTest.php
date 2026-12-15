<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Admin;

use App\ApiClient\PermissionKey;
use App\Support\Admin\AdminMenu;
use App\Support\Admin\AdminMenuEntry;
use App\Support\Admin\AdminMenuGroup;
use PHPUnit\Framework\TestCase;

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

        $this->assertSame(
            ['Home', 'People', 'Programs', 'Sessions', 'Categories', 'Report 10', 'Report 9', 'Settings', 'Task lists', 'API keys', 'apps'],
            array_map(static fn (AdminMenuEntry $entry): string => $entry->label, $menu->entries()),
            'People before Programs before Reports by heading, then Ops Settings and Developer below the rule; the marked first in their group; case aside, letter by letter.',
        );
        $this->assertSame([true, true], [$menu->entries()[2]->marked, $menu->entries()[3]->marked]);
        $this->assertFalse($menu->entries()[4]->marked);
    }

    public function test_an_empty_menu_has_no_entries(): void
    {
        $this->assertSame([], (new AdminMenu)->entries());
    }

    public function test_two_entries_may_not_open_one_route(): void
    {
        $menu = new AdminMenu;
        $menu->add(new AdminMenuEntry('Task lists', 'admin.taskLists'));

        $this->expectException(\LogicException::class);
        $menu->add(new AdminMenuEntry('Task lists again', 'admin.taskLists'));
    }

    public function test_a_person_is_offered_an_entry_only_when_they_hold_its_permission(): void
    {
        $menu = new AdminMenu;
        $menu->add(new AdminMenuEntry('Home', 'admin.home'));
        $menu->add(new AdminMenuEntry('Settings', 'admin.settings', 'readPaymentSettings'));
        $menu->add(new AdminMenuEntry('Jobs', 'admin.jobs', 'listJobQueueItems'));
        $asked = [];

        $offered = $menu->entriesFor(static function (PermissionKey|string $permission) use (&$asked): bool {
            $asked[] = $permission;

            return $permission === 'listJobQueueItems';
        });

        $this->assertSame(['Home', 'Jobs'], array_map(static fn (AdminMenuEntry $entry): string => $entry->label, $offered));
        $this->assertSame(['listJobQueueItems', 'readPaymentSettings'], $asked, 'Only an entry that names a permission is asked about.');
    }

    public function test_an_entry_whose_read_also_asks_a_permission_is_offered_to_its_holder(): void
    {
        $menu = new AdminMenu;
        $menu->add(new AdminMenuEntry('Documents', 'admin.documents.index', PermissionKey::MessagesDocumentView, 'setDocumentSigning'));

        $this->assertSame([], $menu->entriesFor(static fn (PermissionKey|string $asked): bool => $asked === 'listDocuments'), 'Its read answers neither the public read alone nor nothing.');
        $this->assertCount(1, $menu->entriesFor(static fn (PermissionKey|string $asked): bool => $asked === PermissionKey::MessagesDocumentView));
        $this->assertCount(1, $menu->entriesFor(static fn (PermissionKey|string $asked): bool => $asked === 'setDocumentSigning'));
    }

    public function test_a_person_is_offered_the_entries_that_ask_nothing_and_those_whose_permission_they_hold(): void
    {
        $menu = new AdminMenu;
        $menu->add(new AdminMenuEntry('Home', 'admin.home'));
        $menu->add(new AdminMenuEntry('Plugins', 'admin.plugins', 'listPlugins'));
        $menu->add(new AdminMenuEntry('Imports', 'admin.imports', 'listImportRuns'));

        $offered = $menu->entriesFor(static fn (PermissionKey|string $permission): bool => $permission === 'listImportRuns');

        $this->assertSame(['Home', 'Imports'], array_map(static fn (AdminMenuEntry $entry): string => $entry->label, $offered));
        $this->assertSame(['Home'], array_map(static fn (AdminMenuEntry $entry): string => $entry->label, $menu->entriesFor(static fn (PermissionKey|string $permission): bool => false)));
    }
}
