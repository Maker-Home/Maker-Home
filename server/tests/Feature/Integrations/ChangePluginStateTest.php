<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations;

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\PluginState;
use App\Services\Integrations\PluginAdministration;
use App\Services\Integrations\PluginDependents;
use App\Support\Database\PostgresNamedLock;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Notifications\NotificationSettings;
use App\Support\Refusal;
use App\Support\SettingDeclarations;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeActorContext;
use Tests\Support\Integrations\FakeSettingDependency;
use Tests\Support\Integrations\ScriptedPlugin;
use Tests\Support\Integrations\TestPluginFolders;
use Tests\Support\SecondFactor\ShortWaitLock;
use Tests\Support\StaticSettings;

/**
 * The operation changePluginState (docs/design.md INT-12, INT-15, SEC-25, R213): a plugin is enabled and
 * disabled, and nothing else; one that does not fit is refused Enable and is always disabled, whatever
 * waits on it, since it is handed to nothing; one that something still depends on is refused Disable, in
 * words that name what; enabling one is in the audit trail; one enabled while a setting its manifest
 * marks as needed is unset is refused, naming each; and two changes of state go one after the other.
 */
final class ChangePluginStateTest extends IntegrationsTestCase
{
    private StaticSettings $settings;

    public function test_a_plugin_is_enabled_and_disabled_and_each_change_is_audited(): void
    {
        $plugin = $this->plugin($this->placePlugin());
        // Another transport in use carries email, so email does not depend on this one (INT-13).
        $this->enable($this->placePlugin());
        [$adminId, $as] = $this->person([Permission::SystemPluginDisable, Permission::SystemPluginEnable, Permission::SystemPluginTest]);
        $this->permissions->reach($adminId, $plugin->id);

        $inUse = $this->callOperationFromRead('PUT', '/api/v1/plugins/'.$plugin->id->value.'/state', ['state' => 'inUse'], $as);
        $off = $this->callOperationFromRead('PUT', '/api/v1/plugins/'.$plugin->id->value.'/state', ['state' => 'off'], $as);

        $inUse->assertStatus(200)->assertJsonPath('sections.0.settings.state', 'inUse')->assertJsonPath('id', $plugin->id->value);
        $off->assertStatus(200)->assertJsonPath('sections.0.settings.state', 'off')->assertJsonPath('sections.0.settings.incomingWebhookAddress', null);
        $this->assertSame('no-store', $inUse->headers->get('Cache-Control'));
        $this->assertSame(['created', 'updated', 'updated'], DB::table('audit_entries')->where('record_type', 'pluginRecord')
            ->where('record_public_id', $plugin->id->value)->orderBy('sequence')->pluck('action')->all());
    }

    public function test_a_plugin_built_for_another_version_is_refused_enable_and_is_disabled(): void
    {
        $plugin = $this->plugin($this->placePlugin(['contractVersion' => '9']));
        [$adminId, $as] = $this->person([Permission::SystemPluginDisable, Permission::SystemPluginEnable, Permission::SystemPluginTest]);
        $this->permissions->reach($adminId, $plugin->id);

        $this->callOperationFromRead('PUT', '/api/v1/plugins/'.$plugin->id->value.'/state', ['state' => 'inUse'], $as)
            ->assertStatus(422)->assertJsonPath('error.code', 'interfaceVersionMismatch');
        $this->callOperationFromRead('PUT', '/api/v1/plugins/'.$plugin->id->value.'/state', ['state' => 'off'], $as)->assertStatus(200)->assertJsonPath('sections.0.settings.state', 'off');
    }

    public function test_a_plugin_that_is_on_and_stops_fitting_is_disabled_whatever_waits_on_it(): void
    {
        $plugin = $this->enable($this->placePlugin(), settings: ['signingSecret' => 'state-secret']);
        $body = (string) json_encode(['record' => 'r1', 'id' => 'stranded']);
        $this->sendCall($plugin->id, $body, [ScriptedPlugin::SIGNATURE => ScriptedPlugin::signature($body, 'state-secret')])->assertStatus(204);
        $manifest = $this->folders->root.'/'.$plugin->name().'/manifest.json';
        $fields = (array) json_decode((string) file_get_contents($manifest), true);
        file_put_contents($manifest, (string) json_encode([...$fields, 'contractVersion' => '9']));
        $this->placePlugin();
        $this->assertNotNull($this->plugin($plugin->name())->unfit);

        // It is the only transport that carries email, and a call waits for it: neither is asked of a
        // plugin handed to nothing. Given through the service, since this process's path resolver read
        // the folders before the plugin stopped fitting.
        $off = $this->changeState($plugin->name(), PluginState::Off);
        $inUse = $this->changeState($plugin->name(), PluginState::InUse);

        $this->assertInstanceOf(InstalledPlugin::class, $off);
        $this->assertSame(PluginState::Off, $off->state);
        $this->assertInstanceOf(Refusal::class, $inUse);
        $this->assertSame(RefusalCode::InterfaceVersionMismatch, $inUse->code);
        $this->assertSame(['waiting'], DB::table('incoming_webhooks')->where('plugin_id', $plugin->recordId)->pluck('state')->all(), 'The call is kept, for when a fitting folder is accepted.');
    }

    public function test_the_only_transport_email_goes_by_is_not_disabled_while_it_is_the_only_one(): void
    {
        $only = $this->enable($this->placePlugin());
        [$adminId, $as] = $this->person([Permission::SystemPluginDisable, Permission::SystemPluginEnable, Permission::SystemPluginTest]);
        $this->permissions->reach($adminId, $only->id);

        $refused = $this->callOperationFromRead('PUT', '/api/v1/plugins/'.$only->id->value.'/state', ['state' => 'off'], $as);
        $refused->assertStatus(409)->assertJsonPath('error.code', 'stillDependedOn');
        $this->assertSame(
            "The {$only->name()} plugin cannot be disabled yet: It is the only plugin that is on that carries email, and the setting ".NotificationSettings::EMAIL_TRANSPORT.' is empty, so it goes by this one; turn another on or name one in '.NotificationSettings::EMAIL_TRANSPORT.' first.',
            $refused->json('error.message'),
        );
        $this->assertSame(PluginState::InUse, $this->plugin($only->name())->state, 'Sign-in links and notices still go by it.');

        $this->enable($this->placePlugin());
        $this->callOperationFromRead('PUT', '/api/v1/plugins/'.$only->id->value.'/state', ['state' => 'off'], $as)->assertStatus(200)->assertJsonPath('sections.0.settings.state', 'off');
    }

    public function test_a_change_of_state_waits_for_another_change_of_state_to_commit_and_is_refused_past_the_wait(): void
    {
        $plugin = $this->enable($this->placePlugin());
        $this->enable($this->placePlugin());
        $this->app->instance(NamedLock::class, new ShortWaitLock($this->app->make(PostgresNamedLock::class)));
        $this->app->forgetInstance(PluginAdministration::class);
        config(['database.connections.otherChange' => config('database.connections.'.config('database.default'))]);
        $other = DB::connection('otherChange');
        $other->beginTransaction();
        try {
            $this->assertTrue($this->app->make(PostgresNamedLock::class)->takeForTransaction('plugins.state', 0.0, $other));
            $waited = $this->changeState($plugin->name(), PluginState::Off);
        } finally {
            $other->rollBack();
        }
        $after = $this->changeState($plugin->name(), PluginState::Off);

        $this->assertInstanceOf(Refusal::class, $waited, 'Another change of state had not committed, so what it changes is not known yet.');
        $this->assertSame(RefusalCode::Unavailable, $waited->code);
        $this->assertInstanceOf(InstalledPlugin::class, $after);
        $this->assertSame(PluginState::Off, $after->state);
    }

    public function test_a_plugin_with_calls_still_waiting_is_not_switched_off(): void
    {
        $plugin = $this->enable($this->placePlugin(), settings: ['signingSecret' => 'state-secret']);
        // Another transport in use carries email, so email does not depend on this one (INT-13).
        $this->enable($this->placePlugin());
        $body = (string) json_encode(['record' => 'r1', 'id' => 'c1']);
        $this->sendCall($plugin->id, $body, [ScriptedPlugin::SIGNATURE => ScriptedPlugin::signature($body, 'state-secret')])->assertStatus(204);
        [$adminId, $as] = $this->person([Permission::SystemPluginDisable, Permission::SystemPluginEnable, Permission::SystemPluginTest]);
        $this->permissions->reach($adminId, $plugin->id);

        $refused = $this->callOperationFromRead('PUT', '/api/v1/plugins/'.$plugin->id->value.'/state', ['state' => 'off'], $as);
        $refused->assertStatus(409)->assertJsonPath('error.code', 'stillDependedOn')
            ->assertJsonPath('error.message', "The {$plugin->name()} plugin cannot be disabled yet: It has 1 incoming calls waiting or failed on the webhook queue; disable it once they are settled.");
        $this->workCalls($plugin->id);
        $this->callOperationFromRead('PUT', '/api/v1/plugins/'.$plugin->id->value.'/state', ['state' => 'off'], $as)->assertStatus(200);
    }

    public function test_a_plugin_a_setting_names_for_its_work_is_not_switched_off_until_the_setting_names_another(): void
    {
        $dependency = $this->settingDependency();
        $named = $this->enable($this->placePlugin(['abilities' => ['carriesText']]));
        $other = $this->enable($this->placePlugin(['abilities' => ['carriesText']]));
        // A third transport that carries text, so the notifications part's own setting for texts holds neither.
        $this->enable($this->placePlugin(['abilities' => ['carriesText']]));
        $this->settings->set($dependency->setting, $named->id->value);
        [$adminId, $as] = $this->person([Permission::SystemPluginDisable, Permission::SystemPluginEnable, Permission::SystemPluginTest]);
        $this->permissions->reach($adminId, $named->id);
        $this->permissions->reach($adminId, $other->id);

        $refused = $this->callOperationFromRead('PUT', '/api/v1/plugins/'.$named->id->value.'/state', ['state' => 'off'], $as);

        $refused->assertStatus(409)->assertJsonPath('error.code', 'stillDependedOn');
        $this->assertSame("The {$named->name()} plugin cannot be disabled yet: The setting {$dependency->setting} names it as the plugin that text messages are sent by; name another there first.", $refused->json('error.message'));
        $this->callOperationFromRead('PUT', '/api/v1/plugins/'.$other->id->value.'/state', ['state' => 'off'], $as)->assertStatus(200);
        $this->settings->set($dependency->setting, $other->id->value);
        $this->callOperationFromRead('PUT', '/api/v1/plugins/'.$named->id->value.'/state', ['state' => 'off'], $as)->assertStatus(200);
    }

    public function test_with_the_setting_empty_the_only_plugin_that_is_on_and_does_the_work_is_not_switched_off(): void
    {
        $dependency = $this->settingDependency();
        $only = $this->enable($this->placePlugin(['abilities' => ['carriesText']]));
        $emailOnly = $this->enable($this->placePlugin(['abilities' => ['carriesEmail']]));
        // A second transport that carries email, so the notifications part's own setting holds neither.
        $this->enable($this->placePlugin(['abilities' => ['carriesEmail']]));
        [$adminId, $as] = $this->person([Permission::SystemPluginDisable, Permission::SystemPluginEnable, Permission::SystemPluginTest]);
        $this->permissions->reach($adminId, $only->id);
        $this->permissions->reach($adminId, $emailOnly->id);

        $refused = $this->callOperationFromRead('PUT', '/api/v1/plugins/'.$only->id->value.'/state', ['state' => 'off'], $as);

        $refused->assertStatus(409)->assertJsonPath('error.code', 'stillDependedOn');
        $this->assertStringContainsString("the setting {$dependency->setting} is empty", (string) $refused->json('error.message'));
        $this->callOperationFromRead('PUT', '/api/v1/plugins/'.$emailOnly->id->value.'/state', ['state' => 'off'], $as)->assertStatus(200);
        $this->enable($this->placePlugin(['abilities' => ['carriesText']]));
        $this->callOperationFromRead('PUT', '/api/v1/plugins/'.$only->id->value.'/state', ['state' => 'off'], $as)->assertStatus(200);
    }

    public function test_a_plugin_is_refused_enable_while_a_setting_its_manifest_marks_as_needed_is_unset_and_each_is_named(): void
    {
        $settings = TestPluginFolders::scriptedManifest('unused')['settings'];
        $settings[0]['needed'] = true;
        $settings[1]['needed'] = true;
        $plugin = $this->plugin($this->placePlugin(['settings' => $settings]));
        [$adminId, $as] = $this->person([Permission::SystemPluginDisable, Permission::SystemPluginEnable, Permission::SystemPluginTest]);
        $this->permissions->reach($adminId, $plugin->id);
        $address = '/api/v1/plugins/'.$plugin->id->value.'/state';

        $neither = $this->callOperation('PUT', $address, ['state' => 'inUse'], $as);
        $this->changeSettings($plugin->name(), ['signingSecret' => 'needed-secret', 'fromName' => '  ']);
        $oneEmpty = $this->callOperation('PUT', $address, ['state' => 'inUse'], $as);
        $off = $this->callOperation('PUT', $address, ['state' => 'off'], $as);
        $this->changeSettings($plugin->name(), ['fromName' => 'The sender']);
        $both = $this->callOperation('PUT', $address, ['state' => 'inUse'], $as);

        $neither->assertStatus(422)->assertJsonPath('error.code', 'settingsNeeded');
        $this->assertSame(['signingSecret', 'fromName'], array_keys((array) $neither->json('error.fields')), 'The refusal names each needed setting that is unset, and no other.');
        $this->assertStringContainsString('signingSecret, fromName', (string) $neither->json('error.message'));
        $oneEmpty->assertStatus(422)->assertJsonPath('error.code', 'settingsNeeded');
        $this->assertSame(['fromName'], array_keys((array) $oneEmpty->json('error.fields')), 'A text of nothing but spaces is not set.');
        $oneEmpty->assertJsonPath('error.message', 'Set fromName before the plugin is used.');
        $off->assertStatus(200)->assertJsonPath('sections.0.settings.state', 'off');
        $both->assertStatus(200)->assertJsonPath('sections.0.settings.state', 'inUse');
    }

    public function test_a_state_there_is_not_an_undeclared_field_and_another_persons_plugin_are_refused(): void
    {
        $plugin = $this->plugin($this->placePlugin());
        [$adminId, $as] = $this->person([Permission::SystemPluginDisable, Permission::SystemPluginEnable, Permission::SystemPluginTest]);
        [, $other] = $this->person([Permission::SystemPluginDisable, Permission::SystemPluginEnable, Permission::SystemPluginTest]);
        $this->permissions->reach($adminId, $plugin->id);

        foreach (['removed', 'closing', 'historyOnly'] as $state) {
            $this->callOperationFromRead('PUT', '/api/v1/plugins/'.$plugin->id->value.'/state', ['state' => $state], $as)->assertStatus(400);
        }
        $this->callOperationFromRead('PUT', '/api/v1/plugins/'.$plugin->id->value.'/state', ['state' => 'inUse', 'why' => 'x'], $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['why']]]);
        $this->callOperationFromRead('PUT', '/api/v1/plugins/'.$plugin->id->value.'/state', ['state' => 'inUse'], $other)->assertStatus(404);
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

    /**
     * Give a plugin a state as an admin would, through the service the operation uses.
     *
     * @param  string  $name  The plugin's name.
     * @param  PluginState  $state  The state.
     */
    private function changeState(string $name, PluginState $state): InstalledPlugin|Refusal
    {
        $administration = $this->app->make(PluginAdministration::class);

        return $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), fn (): InstalledPlugin|Refusal => DB::transaction(fn (): InstalledPlugin|Refusal => $administration->changeState($this->plugin($name), $state)));
    }

    /**
     * A setting of the test's own that names the plugin text messages go by, declared through the seam
     * a part uses, with every setting read from values the test sets.
     */
    private function settingDependency(): FakeSettingDependency
    {
        $dependency = new FakeSettingDependency($this->app->make(SettingDeclarations::class), $this->app->make(PluginDependents::class));
        $values = [];
        foreach ($this->app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $values[$name] = $declaration->default;
        }
        $this->settings = new StaticSettings($values);
        $this->app->instance(SettingsReader::class, $this->settings);

        return $dependency;
    }
}
