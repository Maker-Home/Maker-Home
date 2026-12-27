<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations;

use App\Contracts\Capabilities\PluginCell;
use App\Contracts\Capabilities\PluginColumn;
use App\Contracts\Capabilities\PluginRow;
use App\Contracts\Capabilities\PluginTable;
use App\Contracts\Capabilities\PluginText;
use App\Enums\Catalogue\Permission;
use App\Enums\Integrations\PluginCellType;
use App\Support\Integrations\InstalledPlugin;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * The operation readPluginSection: one section a plugin describes, a table a page at a time by the API's
 * cursors and any other whole, under the section's own permission (INT-6, API-5, SEC-10).
 */
final class ReadPluginSectionTest extends PluginPageTestCase
{
    public function test_a_table_is_read_a_page_at_a_time_on_and_back(): void
    {
        $plugin = $this->tabled();
        [, $as] = $this->reaching($plugin, [Permission::SystemPluginView, Permission::SystemPluginSettingView]);

        $first = $this->read($plugin, 'payouts', $as, '?limit=2&returnTotalSize=true');
        $second = $this->read($plugin, 'payouts', $as, '?limit=2&cursor='.urlencode((string) $first->json('table.nextCursor')));
        $back = $this->read($plugin, 'payouts', $as, '?limit=2&cursor='.urlencode((string) $second->json('table.previousCursor')));

        $first->assertStatus(200)->assertJsonPath('type', 'table')->assertJsonPath('key', 'payouts')->assertJsonPath('table.totalSize', 5)->assertJsonPath('table.totalSizeIsMore', true)
            ->assertJsonPath('table.items.0.cells.0.text', 'Row 1')->assertJsonPath('table.previousCursor', null);
        $second->assertStatus(200)->assertJsonPath('table.items.0.cells.0.text', 'Row 3')->assertJsonPath('table.items.1.cells.0.text', 'Row 4');
        $back->assertStatus(200)->assertJsonPath('table.items.0.cells.0.text', 'Row 1')->assertJsonPath('table.previousCursor', null);
    }

    public function test_a_cursor_another_list_gave_is_refused(): void
    {
        $plugin = $this->tabled();
        $other = $this->tabled();
        [$personId, $as] = $this->reaching($plugin, [Permission::SystemPluginView, Permission::SystemPluginSettingView]);
        $this->permissions->authorize($personId, $other->id);
        $cursor = (string) $this->read($other, 'payouts', $as, '?limit=2')->json('table.nextCursor');

        $response = $this->read($plugin, 'payouts', $as, '?limit=2&cursor='.urlencode($cursor));

        $response->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonPath('error.fields.cursor', 'This is not a cursor this list gave out.');
    }

    public function test_a_section_the_caller_may_not_be_shown_and_a_key_of_none_are_refused_naming_the_permission_to_see_its_settings(): void
    {
        $plugin = $this->tabled();
        [, $as] = $this->reaching($plugin, [Permission::SystemPluginView, Permission::SystemImportRunView]);

        $hidden = $this->read($plugin, 'payouts', $as);
        $none = $this->read($plugin, 'noSuchSection', $as);

        $hidden->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', Permission::SystemPluginSettingView->value);
        $none->assertStatus(403)->assertJsonPath('error.permission', Permission::SystemPluginSettingView->value);
        $this->read($plugin, 'runs', $as)->assertStatus(200)->assertJsonPath('text.text', 'The runs.');
    }

    public function test_a_section_of_another_type_is_answered_whole(): void
    {
        $plugin = $this->pagePlugin();
        [, $as] = $this->reaching($plugin, [Permission::SystemPluginView, Permission::SystemPluginSettingView]);

        $response = $this->read($plugin, 'invoice', $as, '?limit=1');

        $response->assertStatus(200)->assertJsonPath('type', 'form')->assertJsonPath('title', 'Send an invoice')->assertJsonCount(7, 'form.fields')->assertJsonPath('table', null);
    }

    /** A plugin of a table of five rows, the outside system holding more, and a text shown with the permission to view imports. */
    private function tabled(): InstalledPlugin
    {
        return $this->pagePlugin(static fn (): array => [
            new PluginTable('payouts', [new PluginColumn('note', 'Note', PluginCellType::Text)], array_map(static fn (int $row): PluginRow => new PluginRow(['note' => PluginCell::text("Row {$row}")]), range(1, 5)), true, 'Payouts'),
            new PluginText('runs', 'The runs.', permission: Permission::SystemImportRunView),
        ]);
    }

    /**
     * Read a section.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     * @param  string  $key  The section's key.
     * @param  array<string, string>  $as  Who reads it.
     * @param  string  $query  The page asked, as a query.
     * @return TestResponse<Response>
     */
    private function read(InstalledPlugin $plugin, string $key, array $as, string $query = ''): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/plugins/'.$plugin->id->value.'/sections/'.$key.$query, headers: $as);
    }

    public function test_a_plugin_that_throws_is_answered_unavailable_and_not_as_a_permission_missing(): void
    {
        $plugin = $this->tabled();
        $this->script->misbehave($plugin->name(), 'sections', 'throw');
        [, $as] = $this->reaching($plugin, [Permission::SystemPluginView, Permission::SystemPluginSettingView]);

        $response = $this->read($plugin, 'payouts', $as);

        $response->assertStatus(503)->assertJsonPath('error.code', 'unavailable');
    }
}
