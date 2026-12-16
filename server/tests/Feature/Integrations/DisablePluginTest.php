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
use App\Support\PublicId;
use App\Support\Refusal;
use App\Support\SettingDeclarations;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeActorContext;
use Tests\Support\Integrations\FakeSettingDependency;
use Tests\Support\Integrations\ScriptedPlugin;
use Tests\Support\SecondFactor\ShortWaitLock;
use Tests\Support\StaticSettings;

/**
 * The operation disablePlugin (docs/design.md INT-12, INT-15, SEC-25, R213): a plugin is taken out of use,
 * and that is in the audit trail; one that does not fit is always disabled, whatever waits on it, since it
 * is handed to nothing, and so is one whose folder is gone, by its record, which no other operation reads; one that something still depends on is refused, in words that name what; two
 * changes of state go one after the other; it takes no body, and another person's plugin is answered as
 * one that is not there.
 */
final class DisablePluginTest extends IntegrationsTestCase
{
    private StaticSettings $settings;

    public function test_a_plugin_is_disabled_and_the_change_is_audited(): void
    {
        $plugin = $this->enable($this->placePlugin());
        // Another transport in use carries email, so email does not depend on this one (INT-13).
        $this->enable($this->placePlugin());
        [$adminId, $as] = $this->person([Permission::SystemPluginDisable]);
        $this->permissions->authorize($adminId, $plugin->id);
        $before = DB::table('audit_entries')->where('record_type', 'pluginRecord')->where('record_public_id', $plugin->id->value)->count();

        $off = $this->callOperationFromRead('POST', '/api/v1/plugins/'.$plugin->id->value.'/disable', null, $as);

        $off->assertStatus(200)->assertJsonPath('sections.0.settings.state', 'off')->assertJsonPath('sections.0.settings.incomingWebhookUrl', null);
        $this->assertSame('no-store', $off->headers->get('Cache-Control'));
        $this->assertSame($before + 1, DB::table('audit_entries')->where('record_type', 'pluginRecord')->where('record_public_id', $plugin->id->value)->count());
    }

    public function test_a_plugin_built_for_another_version_is_disabled(): void
    {
        $plugin = $this->plugin($this->placePlugin(['contractVersion' => '99']));
        [$adminId, $as] = $this->person([Permission::SystemPluginDisable]);
        $this->permissions->authorize($adminId, $plugin->id);

        $this->callOperationFromRead('POST', '/api/v1/plugins/'.$plugin->id->value.'/disable', null, $as)->assertStatus(200)->assertJsonPath('sections.0.settings.state', 'off');
    }

    public function test_a_plugin_that_is_on_and_stops_fitting_is_disabled_whatever_waits_on_it(): void
    {
        $plugin = $this->enable($this->placePlugin(), settings: ['signingSecret' => 'state-secret']);
        $body = (string) json_encode(['record' => 'r1', 'id' => 'stranded']);
        $this->sendCall($plugin->id, $body, [ScriptedPlugin::SIGNATURE => ScriptedPlugin::signature($body, 'state-secret')])->assertStatus(204);
        $manifest = $this->folders->root.'/'.$plugin->name().'/manifest.json';
        $fields = (array) json_decode((string) file_get_contents($manifest), true);
        file_put_contents($manifest, (string) json_encode([...$fields, 'contractVersion' => '99']));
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
        [$adminId, $as] = $this->person([Permission::SystemPluginDisable, Permission::SystemPluginEnable]);
        $this->permissions->authorize($adminId, $only->id);

        $refused = $this->callOperationFromRead('POST', '/api/v1/plugins/'.$only->id->value.'/disable', null, $as);
        $refused->assertStatus(409)->assertJsonPath('error.code', 'stillDependedOn');
        $this->assertSame(
            "The {$only->name()} plugin cannot be disabled yet: It is the only plugin that is on that carries email, and the setting ".NotificationSettings::EMAIL_TRANSPORT.' is empty, so it goes by this one; turn another on or name one in '.NotificationSettings::EMAIL_TRANSPORT.' first.',
            $refused->json('error.message'),
        );
        $this->assertSame(PluginState::InUse, $this->plugin($only->name())->state, 'Sign-in links and notices still go by it.');

        $this->enable($this->placePlugin());
        $this->callOperationFromRead('POST', '/api/v1/plugins/'.$only->id->value.'/disable', null, $as)->assertStatus(200)->assertJsonPath('sections.0.settings.state', 'off');
    }

    public function test_a_change_of_state_waits_for_another_change_of_state_to_commit_and_is_refused_past_the_wait(): void
    {
        $plugin = $this->enable($this->placePlugin());
        $this->enable($this->placePlugin());
        $this->swap(NamedLock::class, new ShortWaitLock($this->app->make(PostgresNamedLock::class)));
        $this->app->forgetInstance(PluginAdministration::class);
        config(['database.connections.otherChange' => config('database.connections.'.config('database.default'))]);
        $other = DB::connection('otherChange');
        $other->beginTransaction();
        try {
            $this->assertTrue($this->app->make(PostgresNamedLock::class)->acquireForTransaction('plugins.state', 0.0, $other));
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
        [$adminId, $as] = $this->person([Permission::SystemPluginDisable, Permission::SystemPluginEnable]);
        $this->permissions->authorize($adminId, $plugin->id);

        $refused = $this->callOperationFromRead('POST', '/api/v1/plugins/'.$plugin->id->value.'/disable', null, $as);
        $refused->assertStatus(409)->assertJsonPath('error.code', 'stillDependedOn')
            ->assertJsonPath('error.message', "The {$plugin->name()} plugin cannot be disabled yet: It has 1 incoming calls waiting or failed on the webhook queue; disable it once they are settled.");
        $this->workCalls($plugin->id);
        $this->callOperationFromRead('POST', '/api/v1/plugins/'.$plugin->id->value.'/disable', null, $as)->assertStatus(200);
    }

    public function test_a_plugin_a_setting_names_for_its_work_is_not_switched_off_until_the_setting_names_another(): void
    {
        $dependency = $this->settingDependency();
        $named = $this->enable($this->placePlugin(['abilities' => ['carriesText']]));
        $other = $this->enable($this->placePlugin(['abilities' => ['carriesText']]));
        // A third transport that carries text, so the notifications part's own setting for texts holds neither.
        $this->enable($this->placePlugin(['abilities' => ['carriesText']]));
        $this->settings->set($dependency->setting, $named->id->value);
        [$adminId, $as] = $this->person([Permission::SystemPluginDisable, Permission::SystemPluginEnable]);
        $this->permissions->authorize($adminId, $named->id);
        $this->permissions->authorize($adminId, $other->id);

        $refused = $this->callOperationFromRead('POST', '/api/v1/plugins/'.$named->id->value.'/disable', null, $as);

        $refused->assertStatus(409)->assertJsonPath('error.code', 'stillDependedOn');
        $this->assertSame("The {$named->name()} plugin cannot be disabled yet: The setting {$dependency->setting} names it as the plugin that text messages are sent by; name another there first.", $refused->json('error.message'));
        $this->callOperationFromRead('POST', '/api/v1/plugins/'.$other->id->value.'/disable', null, $as)->assertStatus(200);
        $this->settings->set($dependency->setting, $other->id->value);
        $this->callOperationFromRead('POST', '/api/v1/plugins/'.$named->id->value.'/disable', null, $as)->assertStatus(200);
    }

    public function test_with_the_setting_empty_the_only_plugin_that_is_on_and_does_the_work_is_not_switched_off(): void
    {
        $dependency = $this->settingDependency();
        $only = $this->enable($this->placePlugin(['abilities' => ['carriesText']]));
        $emailOnly = $this->enable($this->placePlugin(['abilities' => ['carriesEmail']]));
        // A second transport that carries email, so the notifications part's own setting holds neither.
        $this->enable($this->placePlugin(['abilities' => ['carriesEmail']]));
        [$adminId, $as] = $this->person([Permission::SystemPluginDisable, Permission::SystemPluginEnable]);
        $this->permissions->authorize($adminId, $only->id);
        $this->permissions->authorize($adminId, $emailOnly->id);

        $refused = $this->callOperationFromRead('POST', '/api/v1/plugins/'.$only->id->value.'/disable', null, $as);

        $refused->assertStatus(409)->assertJsonPath('error.code', 'stillDependedOn');
        $this->assertStringContainsString("the setting {$dependency->setting} is empty", (string) $refused->json('error.message'));
        $this->callOperationFromRead('POST', '/api/v1/plugins/'.$emailOnly->id->value.'/disable', null, $as)->assertStatus(200);
        $this->enable($this->placePlugin(['abilities' => ['carriesText']]));
        $this->callOperationFromRead('POST', '/api/v1/plugins/'.$only->id->value.'/disable', null, $as)->assertStatus(200);
    }

    public function test_a_plugin_that_is_on_whose_folder_is_gone_or_whose_manifest_no_longer_reads_is_disabled_by_its_record(): void
    {
        $removed = $this->enable($this->placePlugin());
        $unreadable = $this->enable($this->placePlugin());
        $folder = $this->folders->root.'/'.$removed->name();
        foreach (array_diff(scandir($folder) ?: [], ['.', '..']) as $file) {
            unlink($folder.'/'.$file);
        }
        rmdir($folder);
        file_put_contents($this->folders->root.'/'.$unreadable->name().'/manifest.json', '{"name": ');
        [$adminId, $as] = $this->person([Permission::SystemPluginDisable, Permission::SystemPluginView, Permission::SystemPluginSettingView]);
        $before = DB::table('audit_entries')->where('record_type', 'pluginRecord')->count();

        foreach ([$removed, $unreadable] as $plugin) {
            $this->permissions->authorize($adminId, $plugin->id);
            $this->assertSame(
                $this->callOperation('GET', '/api/v1/plugins/'.str_repeat('Z', PublicId::LENGTH), headers: $as)->getStatusCode(),
                $this->callOperation('GET', '/api/v1/plugins/'.$plugin->id->value, headers: $as)->getStatusCode(),
                'Its read is answered as an id of none, as before.',
            );

            $off = $this->callOperation('POST', '/api/v1/plugins/'.$plugin->id->value.'/disable', headers: $as);
            $off->assertStatus(200)->assertExactJson(['id' => $plugin->id->value, 'name' => $plugin->name(), 'capability' => null, 'sections' => [], 'filesMissing' => true]);
            $this->assertSame('off', DB::table('plugins')->where('public_id', $plugin->id->value)->value('state'));
        }
        $this->assertSame($before + 2, DB::table('audit_entries')->where('record_type', 'pluginRecord')->count(), 'Each change is in the audit trail.');
    }

    public function test_a_body_and_another_persons_plugin_are_refused(): void
    {
        $plugin = $this->enable($this->placePlugin());
        $this->enable($this->placePlugin());
        [$adminId, $as] = $this->person([Permission::SystemPluginDisable]);
        [, $other] = $this->person([Permission::SystemPluginDisable]);
        $this->permissions->authorize($adminId, $plugin->id);

        $this->callOperationFromRead('POST', '/api/v1/plugins/'.$plugin->id->value.'/disable', ['state' => 'off'], $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['state']]]);
        $this->callOperationFromRead('POST', '/api/v1/plugins/'.$plugin->id->value.'/disable', null, $other)->assertStatus(403);
        $this->assertSame(PluginState::InUse, $this->plugin($plugin->name())->state);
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
     * A setting of the test's own that names the plugin text messages go by, declared through the contract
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
        $this->swap(SettingsReader::class, $this->settings);

        return $dependency;
    }
}
