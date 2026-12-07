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
        $menu->add(new AdminMenuEntry('Task lists', 'admin.taskLists', 10));
        $menu->add(new AdminMenuEntry('People', 'admin.people', 10));
        $menu->add(new AdminMenuEntry('Home', 'admin.home', 0));

        $this->assertSame(['Home', 'People', 'Task lists', 'Settings'], array_map(static fn (AdminMenuEntry $entry): string => $entry->label, $menu->entries()));
    }

    public function test_an_empty_menu_has_no_entries(): void
    {
        $this->assertSame([], (new AdminMenu)->entries());
    }

    public function test_two_entries_may_not_open_one_route(): void
    {
        $menu = new AdminMenu;
        $menu->add(new AdminMenuEntry('Task lists', 'admin.taskLists', 10));

        $this->expectException(\LogicException::class);
        $menu->add(new AdminMenuEntry('Task lists again', 'admin.taskLists', 20));
    }

    public function test_a_person_is_offered_an_entry_only_when_they_hold_its_permission(): void
    {
        $menu = new AdminMenu;
        $menu->add(new AdminMenuEntry('Home', 'admin.home', 0));
        $menu->add(new AdminMenuEntry('Settings', 'admin.settings', 70, 'readPaymentSettings'));
        $menu->add(new AdminMenuEntry('Jobs', 'admin.jobs', 71, 'listJobQueueItems'));
        $asked = [];

        $offered = $menu->entriesFor(static function (PermissionKey|string $permission) use (&$asked): bool {
            $asked[] = $permission;

            return $permission === 'listJobQueueItems';
        });

        $this->assertSame(['Home', 'Jobs'], array_map(static fn (AdminMenuEntry $entry): string => $entry->label, $offered));
        $this->assertSame(['readPaymentSettings', 'listJobQueueItems'], $asked, 'Only an entry that names a permission is asked about.');
    }

    public function test_an_entry_whose_read_also_asks_a_permission_is_offered_to_its_holder(): void
    {
        $menu = new AdminMenu;
        $menu->add(new AdminMenuEntry('Documents', 'admin.documents.index', 70, PermissionKey::MessagesDocumentView, 'setDocumentSigning'));

        $this->assertSame([], $menu->entriesFor(static fn (PermissionKey|string $asked): bool => $asked === 'listDocuments'), 'Its read answers neither the public read alone nor nothing.');
        $this->assertCount(1, $menu->entriesFor(static fn (PermissionKey|string $asked): bool => $asked === PermissionKey::MessagesDocumentView));
        $this->assertCount(1, $menu->entriesFor(static fn (PermissionKey|string $asked): bool => $asked === 'setDocumentSigning'));
    }

    public function test_a_person_is_offered_the_entries_that_ask_nothing_and_those_whose_permission_they_hold(): void
    {
        $menu = new AdminMenu;
        $menu->add(new AdminMenuEntry('Home', 'admin.home', 0));
        $menu->add(new AdminMenuEntry('Plugins', 'admin.plugins', 70, 'listPlugins'));
        $menu->add(new AdminMenuEntry('Imports', 'admin.imports', 78, 'listImportRuns'));

        $offered = $menu->entriesFor(static fn (PermissionKey|string $permission): bool => $permission === 'listImportRuns');

        $this->assertSame(['Home', 'Imports'], array_map(static fn (AdminMenuEntry $entry): string => $entry->label, $offered));
        $this->assertSame(['Home'], array_map(static fn (AdminMenuEntry $entry): string => $entry->label, $menu->entriesFor(static fn (PermissionKey|string $permission): bool => false)));
    }
}
