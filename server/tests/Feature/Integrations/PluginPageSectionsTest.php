<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations;

use App\Contracts\ActorContext;
use App\Contracts\Capabilities\PluginCell;
use App\Contracts\Capabilities\PluginColumn;
use App\Contracts\Capabilities\PluginRecordReference;
use App\Contracts\Capabilities\PluginRow;
use App\Contracts\Capabilities\PluginTable;
use App\Contracts\Capabilities\PluginText;
use App\Enums\Catalogue\Permission;
use App\Enums\Integrations\PluginCellType;
use App\Enums\Integrations\PluginReferenceType;
use App\Models\People\Person;
use Database\Fixtures\PersonFixture;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeActorContext;

/**
 * The read of a plugin that describes its page: its sections after the core's facts, each shown under its
 * own permission, each action saying whether the caller holds its permission, a record a cell names read
 * by its id, and a page that holds a secret or breaks a rule shown not at all (INT-6, INT-11, SEC-4, SEC-19).
 */
final class PluginPageSectionsTest extends PluginPageTestCase
{
    public function test_the_sections_a_plugin_describes_follow_the_settings_in_its_order_each_of_its_type(): void
    {
        $plugin = $this->pagePlugin();
        [, $as] = $this->reaching($plugin, [Permission::SystemPluginView, Permission::SystemPluginSettingView, Permission::SystemPluginSettingEdit]);

        $response = $this->callOperation('GET', '/api/v1/plugins/'.$plugin->id->value, headers: $as);

        $response->assertStatus(200);
        $this->assertSame([['settings', 'settings'], ['text', 'about'], ['facts', 'account'], ['actions', 'tools'], ['form', 'invoice'], ['table', 'payouts']], array_map(static fn (array $section): array => [$section['type'], $section['key']], (array) $response->json('sections')));
        $response->assertJsonPath('sections.0.title', null)->assertJsonPath('sections.1.title', 'About')
            ->assertJsonPath('sections.1.text.text', "Payouts are read **each night**.\n\n<script>alert(1)</script>")
            ->assertJsonPath('sections.2.facts.lines.0.label', 'Account')
            ->assertJsonPath('sections.3.actions.actions.1.enabled', false)->assertJsonPath('sections.3.actions.actions.1.disabledReason', 'Nothing to archive yet.')
            ->assertJsonPath('sections.3.actions.actions.2.confirm', 'Try it now?')->assertJsonPath('sections.3.actions.actions.3.opens', 'invoice')
            ->assertJsonPath('sections.4.form.action.key', 'sendInvoice')->assertJsonPath('sections.4.form.fields.5.choices.1.name', 'Savings')
            ->assertJsonPath('sections.4.form.fields.6.secret', true)->assertJsonPath('sections.4.form.fields.6.value', null)
            ->assertJsonPath('sections.5.table.columns.4.type', 'money')->assertJsonPath('sections.5.table.items.1.cells.2.column', 'amount')->assertJsonPath('sections.5.table.items.1.cells.2.money', ['amount' => 4500, 'currency' => 'USD'])
            ->assertJsonPath('sections.5.table.totalSize', 2)->assertJsonPath('sections.5.table.nextCursor', null);
        $this->assertStringNotContainsString(self::SECRET, (string) $response->getContent());
    }

    public function test_a_section_is_shown_only_under_its_permission_an_action_says_whether_the_caller_may_press_it_and_a_caller_shown_none_is_refused(): void
    {
        $plugin = $this->pagePlugin();
        [, $viewer] = $this->reaching($plugin, [Permission::SystemPluginView, Permission::SystemPluginSettingView, Permission::SystemPluginInvoke]);
        [, $looker] = $this->reaching($plugin, [Permission::SystemPluginView, Permission::SystemPluginSettingView, Permission::SystemPluginSettingEdit]);
        [, $importer] = $this->reaching($plugin, [Permission::SystemPluginView, Permission::SystemImportRunView]);

        $viewing = $this->callOperation('GET', '/api/v1/plugins/'.$plugin->id->value, headers: $viewer);
        $looking = $this->callOperation('GET', '/api/v1/plugins/'.$plugin->id->value, headers: $looker);
        $importing = $this->callOperation('GET', '/api/v1/plugins/'.$plugin->id->value, headers: $importer);

        $viewing->assertStatus(200)->assertJsonPath('sections.3.actions.actions.0.permission', 'system.pluginSetting.edit')->assertJsonPath('sections.3.actions.actions.0.mayInvoke', false)
            ->assertJsonPath('sections.3.actions.actions.4.mayInvoke', true)->assertJsonPath('sections.3.actions.actions.2.mayInvoke', false);
        $looking->assertStatus(200)->assertJsonPath('sections.3.actions.actions.0.mayInvoke', false);
        $importing->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
    }

    public function test_a_section_under_another_permission_is_the_only_one_a_caller_who_holds_that_alone_is_shown(): void
    {
        $plugin = $this->pagePlugin(static fn (): array => [new PluginText('runs', 'The runs.', permission: Permission::SystemImportRunView), new PluginText('about', 'About it.')]);
        [, $importer] = $this->reaching($plugin, [Permission::SystemPluginView, Permission::SystemImportRunView]);

        $response = $this->callOperation('GET', '/api/v1/plugins/'.$plugin->id->value, headers: $importer);

        $response->assertStatus(200)->assertJsonCount(1, 'sections')->assertJsonPath('sections.0.key', 'runs');
    }

    public function test_a_cell_that_names_a_record_carries_it_by_name_and_one_of_an_id_of_none_carries_nothing(): void
    {
        $person = $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), fn (): Person => $this->app->make(PersonFixture::class)->person(name: 'Pat Sample'));
        $plugin = $this->pagePlugin(static fn (): array => [new PluginTable('payers', [new PluginColumn('who', 'Who', PluginCellType::Reference)], [
            new PluginRow(['who' => PluginCell::reference(new PluginRecordReference(PluginReferenceType::Person, $person->publicId()->value))]),
            new PluginRow(['who' => PluginCell::reference(new PluginRecordReference(PluginReferenceType::Area, 'NoSuchArea1'))]),
        ])]);
        [, $as] = $this->reaching($plugin, [Permission::SystemPluginView, Permission::SystemPluginSettingView]);

        $response = $this->callOperation('GET', '/api/v1/plugins/'.$plugin->id->value, headers: $as);

        $response->assertStatus(200)->assertJsonPath('sections.1.table.items.0.cells.0.recordType', 'person')
            ->assertJsonPath('sections.1.table.items.0.cells.0.person.id', $person->publicId()->value)->assertJsonPath('sections.1.table.items.0.cells.0.person.name', 'Pat Sample')
            ->assertJsonPath('sections.1.table.items.0.cells.0.reference', null)
            ->assertJsonPath('sections.1.table.items.1.cells.0.recordType', 'area')->assertJsonPath('sections.1.table.items.1.cells.0.reference', null);
    }

    public function test_a_page_that_names_a_secret_in_any_word_is_shown_not_at_all_and_recorded_as_a_fault_without_it(): void
    {
        $plugin = $this->pagePlugin();
        $this->script->misbehave($plugin->name(), 'sections', 'nonsense');
        [, $as] = $this->reaching($plugin, [Permission::SystemPluginView, Permission::SystemPluginSettingView]);

        $response = $this->callOperation('GET', '/api/v1/plugins/'.$plugin->id->value, headers: $as);

        $response->assertStatus(200)->assertJsonCount(1, 'sections')->assertJsonPath('sections.0.type', 'settings');
        $this->assertStringNotContainsString(self::SECRET, (string) $response->getContent());
        $faults = DB::table('plugin_faults')->where('plugin_id', $plugin->recordId)->get(['type', 'action', 'summary']);
        $this->assertSame([['nonsense', 'messageTransportInterface.sections']], $faults->map(static fn (object $fault): array => [$fault->type, $fault->action])->all());
        $this->assertStringNotContainsString(self::SECRET, (string) json_encode($faults->all()));
    }

    public function test_a_page_of_two_sections_of_one_key_or_of_a_key_of_the_cores_is_shown_not_at_all(): void
    {
        $twice = $this->pagePlugin(static fn (): array => [new PluginText('about', 'One.'), new PluginText('about', 'Two.')]);
        $core = $this->pagePlugin(static fn (): array => [new PluginText('settings', 'Mine.')]);
        [$personId, $as] = $this->reaching($twice, [Permission::SystemPluginView, Permission::SystemPluginSettingView]);
        $this->permissions->authorize($personId, $core->id);

        $this->callOperation('GET', '/api/v1/plugins/'.$twice->id->value, headers: $as)->assertStatus(200)->assertJsonCount(1, 'sections');
        $this->callOperation('GET', '/api/v1/plugins/'.$core->id->value, headers: $as)->assertStatus(200)->assertJsonCount(1, 'sections');
        $this->assertSame(2, DB::table('plugin_faults')->whereIn('plugin_id', [$twice->recordId, $core->recordId])->where('type', 'nonsense')->count());
    }

    public function test_a_caller_shown_only_a_section_the_plugin_describes_finds_it_listed_and_reads_its_page(): void
    {
        $plugin = $this->pagePlugin(static fn (): array => [new PluginText('runs', 'The runs.', permission: Permission::SystemImportRunView)]);
        [, $importer] = $this->reaching($plugin, [Permission::SystemPluginView, Permission::SystemImportRunView]);

        $list = $this->callOperation('GET', '/api/v1/plugins?limit=200', headers: $importer);
        $page = $this->callOperation('GET', '/api/v1/plugins/'.$plugin->id->value, headers: $importer);

        $list->assertStatus(200);
        $listed = collect((array) $list->json('items'))->firstWhere('id', $plugin->id->value);
        $this->assertIsArray($listed, 'The list holds the plugin whose read gives this caller a page.');
        $this->assertSame([], $listed['sections'], 'The list carries none of the plugin\'s own sections.');
        $page->assertStatus(200)->assertJsonPath('sections.0.key', 'runs');
    }
}
