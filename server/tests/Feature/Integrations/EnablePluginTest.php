<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations;

use App\Contracts\ActorContext;
use App\Enums\Catalogue\Permission;
use App\Enums\Integrations\PluginState;
use App\Services\Integrations\PluginAdministration;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeActorContext;
use Tests\Support\Integrations\TestPluginFolders;

/**
 * The operation enablePlugin (docs/design.md INT-12, INT-15, SEC-25, R213): a plugin is put in use, and
 * enabling it is in the audit trail; one that does not fit is refused; one whose manifest marks a setting
 * as needed while it is unset is refused, naming each; it takes no body, and another person's plugin is
 * answered as one that is not there.
 */
final class EnablePluginTest extends IntegrationsTestCase
{
    public function test_a_plugin_is_enabled_and_the_change_is_audited(): void
    {
        $plugin = $this->plugin($this->placePlugin());
        [$adminId, $as] = $this->person([Permission::SystemPluginEnable]);
        $this->permissions->authorize($adminId, $plugin->id);

        $inUse = $this->callOperationFromRead('POST', '/api/v1/plugins/'.$plugin->id->value.'/enable', null, $as);

        $inUse->assertStatus(200)->assertJsonPath('sections.0.settings.state', 'inUse')->assertJsonPath('id', $plugin->id->value);
        $this->assertSame('no-store', $inUse->headers->get('Cache-Control'));
        $this->assertSame(PluginState::InUse, $this->plugin($plugin->name())->state);
        $entries = DB::table('audit_entries')->where('record_type', 'pluginRecord')
            ->where('record_public_id', $plugin->id->value)->orderBy('sequence')->get(['action', 'changes'])->all();
        $this->assertSame(['created'], array_column($entries, 'action'), 'The record made and enabled in one transaction is one entry.');
        $this->assertStringContainsString('"after": "inUse"', (string) $entries[0]->changes);
    }

    public function test_a_plugin_built_for_another_version_is_refused(): void
    {
        $plugin = $this->plugin($this->placePlugin(['contractVersion' => '99']));
        [$adminId, $as] = $this->person([Permission::SystemPluginEnable]);
        $this->permissions->authorize($adminId, $plugin->id);

        $this->callOperationFromRead('POST', '/api/v1/plugins/'.$plugin->id->value.'/enable', null, $as)
            ->assertStatus(422)->assertJsonPath('error.code', 'interfaceVersionMismatch');
        $this->assertSame(PluginState::Off, $this->plugin($plugin->name())->state);
    }

    public function test_a_plugin_is_refused_enable_while_a_setting_its_manifest_marks_as_needed_is_unset_and_each_is_named(): void
    {
        $settings = TestPluginFolders::scriptedManifest('unused')['settings'];
        $settings[0]['needed'] = true;
        $settings[1]['needed'] = true;
        $plugin = $this->plugin($this->placePlugin(['settings' => $settings]));
        [$adminId, $as] = $this->person([Permission::SystemPluginDisable, Permission::SystemPluginEnable]);
        $this->permissions->authorize($adminId, $plugin->id);
        $url = '/api/v1/plugins/'.$plugin->id->value;

        $neither = $this->callOperation('POST', $url.'/enable', null, $as);
        $this->changeSettings($plugin->name(), ['signingSecret' => 'needed-secret', 'fromName' => '  ']);
        $oneEmpty = $this->callOperation('POST', $url.'/enable', null, $as);
        $off = $this->callOperation('POST', $url.'/disable', null, $as);
        $this->changeSettings($plugin->name(), ['fromName' => 'The sender']);
        $both = $this->callOperation('POST', $url.'/enable', null, $as);

        $neither->assertStatus(422)->assertJsonPath('error.code', 'settingsNeeded');
        $this->assertSame(['signingSecret', 'fromName'], array_keys((array) $neither->json('error.fields')), 'The refusal names each needed setting that is unset, and no other.');
        $this->assertStringContainsString('signingSecret, fromName', (string) $neither->json('error.message'));
        $oneEmpty->assertStatus(422)->assertJsonPath('error.code', 'settingsNeeded');
        $this->assertSame(['fromName'], array_keys((array) $oneEmpty->json('error.fields')), 'A text of nothing but spaces is not set.');
        $oneEmpty->assertJsonPath('error.message', 'Set fromName before the plugin is used.');
        $off->assertStatus(200)->assertJsonPath('sections.0.settings.state', 'off');
        $both->assertStatus(200)->assertJsonPath('sections.0.settings.state', 'inUse');
    }

    public function test_a_body_and_another_persons_plugin_are_refused(): void
    {
        $plugin = $this->plugin($this->placePlugin());
        [$adminId, $as] = $this->person([Permission::SystemPluginEnable]);
        [, $other] = $this->person([Permission::SystemPluginEnable]);
        $this->permissions->authorize($adminId, $plugin->id);

        $this->callOperationFromRead('POST', '/api/v1/plugins/'.$plugin->id->value.'/enable', ['state' => 'inUse'], $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['state']]]);
        $this->callOperationFromRead('POST', '/api/v1/plugins/'.$plugin->id->value.'/enable', null, $other)->assertStatus(403);
        $this->assertSame(PluginState::Off, $this->plugin($plugin->name())->state);
    }

    /**
     * Give a plugin settings as an admin would, through the service the operation uses.
     *
     * @param  string  $name  The plugin's name.
     * @param  array<string, string|int|float|bool|null>  $values  The settings.
     */
    private function changeSettings(string $name, array $values): void
    {
        $administration = $this->app->make(PluginAdministration::class);
        $changed = $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), fn (): InstalledPlugin|Refusal => DB::transaction(fn (): InstalledPlugin|Refusal => $administration->changeSettings($this->plugin($name), $values)));
        $this->assertInstanceOf(InstalledPlugin::class, $changed);
    }
}
