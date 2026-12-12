<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations;

use App\Contracts\ActorContext;
use App\Contracts\OperatorDetails;
use App\Contracts\RandomSource;
use App\Contracts\Settings\ReencryptableStore;
use App\Enums\Catalogue\Permission;
use App\Services\Integrations\PluginDependents;
use App\Services\Integrations\PluginRegistry;
use App\Services\Integrations\PluginSecrets;
use App\Services\Integrations\PluginSettingValues;
use App\Support\Secrets\Keyring;
use App\Support\Secrets\MasterKey;
use App\Support\Settings\ReencryptableStores;
use App\Support\Settings\StoredSecret;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeActorContext;
use Tests\Support\FixedOperatorDetails;
use Tests\Support\OneValueStore;
use Tests\Support\Settings\RunningProcesses;
use Tests\Support\Settings\SystemAdminFor;

/**
 * The operation changePluginSettings (docs/design.md INT-6, SEC-4, SEC-25, SEC-65, AUD-9): only the
 * settings the manifest declares, each of its type; a secret is stored encrypted, never answered and
 * recorded as changed without its value; an address that may not be called is refused; the first change
 * makes the plugin's record; each change asks for a reauthentication.
 */
final class ChangePluginSettingsTest extends IntegrationsTestCase
{
    public function test_settings_are_stored_a_secret_encrypted_and_never_answered_or_recorded(): void
    {
        $plugin = $this->plugin($this->placePlugin());
        [$adminId, $as] = $this->person([Permission::SystemPluginSettingEdit]);
        $this->permissions->authorize($adminId, $plugin->id);
        $secret = 'signing-secret-'.$this->ids->next()->value;

        $response = $this->callOperationFromRead('PATCH', '/api/v1/plugins/'.$plugin->id->value.'/settings', ['settings' => [
            'signingSecret' => $secret, 'fromName' => 'Front desk', 'endpoint' => 'https://api.example.com/send', 'retries' => 2,
        ]], $as);

        $response->assertStatus(200)->assertJsonPath('sections.0.settings.settings.0', ['key' => 'signingSecret', 'type' => 'text', 'description' => 'The secret calls are signed with.', 'secret' => true, 'isSet' => true, 'value' => null, 'changeable' => true, 'list' => null, 'choice' => null, 'fields' => [], 'entries' => []])
            ->assertJsonPath('sections.0.settings.settings.1.value', 'Front desk')->assertJsonPath('sections.0.settings.settings.3.value', 2);
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $this->assertStringNotContainsString($secret, (string) $response->getContent());
        $recordId = DB::table('plugins')->where('public_id', $plugin->id->value)->value('id');
        $this->assertNotNull($recordId, 'The first change makes the plugin\'s record, under the id it was listed under.');
        $row = DB::table('plugin_settings')->where('plugin_id', $recordId)->where('key', 'signingSecret')->first();
        $this->assertNotNull($row);
        $this->assertNull($row->value);
        $this->assertStringStartsWith('{enc:', (string) $row->encrypted_value);
        $this->assertSame(0, DB::table('audit_entries')->where('changes', 'like', '%'.$secret.'%')->count());
        $this->assertSame(0, DB::table('log_entries')->where('context', 'like', '%'.$secret.'%')->orWhere('message', 'like', '%'.$secret.'%')->count());
        $this->assertSame(['changePluginSettings'], DB::table('audit_entries')->where('record_type', 'pluginRecord')->where('record_public_id', $plugin->id->value)->pluck('operation_id')->all());
    }

    public function test_the_secrets_are_a_store_the_reencryption_covers_after_the_settings(): void
    {
        $plugin = $this->enable($this->placePlugin(), settings: ['signingSecret' => 'current-key-secret']);
        $stores = $this->app->make(ReencryptableStores::class)->all();
        $names = array_map(static fn (ReencryptableStore $store): string => $store->name(), $stores);
        $position = array_search('Plugin secrets', $names, true);
        $this->assertIsInt($position);
        $secrets = $stores[$position];
        $rowId = (string) DB::table('plugin_settings')->where('plugin_id', $plugin->recordId)->where('key', 'signingSecret')->value('public_id');

        $this->assertSame('Settings', $names[0]);
        $this->assertTrue($secrets->canReencrypt());
        $this->assertNotContains($rowId, array_map(static fn (StoredSecret $secret): string => $secret->id, iterator_to_array($secrets->listUnderOldKeys(), false)), 'A secret under the current keys needs nothing.');
        $this->assertFalse($this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), static fn (): bool => DB::transaction(static fn (): bool => $secrets->reencrypt(new StoredSecret($rowId, '')))));
    }

    public function test_a_secret_set_under_a_retired_key_is_counted_and_encrypted_again_by_the_one_off(): void
    {
        $retired = MasterKey::fromText('7:'.bin2hex(random_bytes(MasterKey::BYTES)));
        $current = MasterKey::fromText('8:'.bin2hex(random_bytes(MasterKey::BYTES)));
        $random = $this->app->make(RandomSource::class);
        $name = $this->placePlugin();
        $this->useKeyring(new Keyring($retired, [], $random));
        $plugin = $this->enable($name, settings: ['signingSecret' => 'kept-across-keys']);
        $row = DB::table('plugin_settings')->where('plugin_id', $plugin->recordId)->where('key', 'signingSecret')->first();
        $this->assertNotNull($row);
        $this->assertStringStartsWith('{enc:7.', (string) $row->encrypted_value);
        $this->useKeyring(new Keyring($current, [$retired], $random));
        $stores = new ReencryptableStores;
        $stores->add('pluginSecrets', fn (): ReencryptableStore => new OneValueStore($this->app->make(PluginSecrets::class), [(string) $row->public_id]));
        $this->swap(ReencryptableStores::class, $stores);
        $this->swap(OperatorDetails::class, new FixedOperatorDetails('server-host', 'operator'));
        $this->resetArtisan();
        $forPerson = SystemAdminFor::make($this->app);
        RunningProcesses::onKeyOf($this->app, $this->app->make(Keyring::class));

        [$dryExit, $dryOutput] = $this->runCommand('mh:oneoff:reencrypt-secrets', ['masterVersion' => '8']);
        [$exit, $output] = $this->runCommand('mh:oneoff:reencrypt-secrets', ['masterVersion' => '8', '--dry-run' => 'no', '--for' => $forPerson->public_id]);

        $this->assertSame(0, $dryExit, $dryOutput);
        $this->assertStringContainsString('Plugin secrets', $dryOutput);
        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('Encrypted again: 1.', $output);
        $this->assertStringStartsWith('{enc:8.', (string) DB::table('plugin_settings')->where('public_id', $row->public_id)->value('encrypted_value'));
        $this->assertSame('kept-across-keys', $this->app->make(PluginSettingValues::class)->settingsOf($this->plugin($name))->text('signingSecret'));
        $this->assertSame($forPerson->public_id, DB::table('audit_entries')->where('record_public_id', $row->public_id)->orderByDesc('sequence')->value('for_person_id'));
    }

    public function test_a_null_takes_a_value_away(): void
    {
        $plugin = $this->enable($this->placePlugin(), settings: ['fromName' => 'Front desk']);
        [$adminId, $as] = $this->person([Permission::SystemPluginSettingEdit]);
        $this->permissions->authorize($adminId, $plugin->id);

        $this->callOperationFromRead('PATCH', '/api/v1/plugins/'.$plugin->id->value.'/settings', ['settings' => ['fromName' => null]], $as)
            ->assertStatus(200)->assertJsonPath('sections.0.settings.settings.1', ['key' => 'fromName', 'type' => 'text', 'description' => 'Who messages come from.', 'secret' => false, 'isSet' => false, 'value' => null, 'changeable' => true, 'list' => null, 'choice' => null, 'fields' => [], 'entries' => []]);
    }

    public function test_a_setting_named_like_an_id_field_is_the_plugins_own_value_and_names_no_record(): void
    {
        $plugin = $this->plugin($this->placePlugin(['settings' => [
            ['key' => 'clientId', 'type' => 'text', 'secret' => false, 'description' => 'The id of the application at the outside system.'],
        ]]));
        [$adminId, $as] = $this->person([Permission::SystemPluginSettingEdit]);
        $this->permissions->authorize($adminId, $plugin->id);
        $outside = 'AeqZhJx9HbMsEUodn4AxPUZMBLe046PMoqOPgoh';
        $response = $this->callOperationFromRead('PATCH', '/api/v1/plugins/'.$plugin->id->value.'/settings', ['settings' => ['clientId' => $outside]], $as);
        $response->assertStatus(200)->assertJsonPath('sections.0.settings.settings.0.value', $outside);
        $recordId = DB::table('plugins')->where('public_id', $plugin->id->value)->value('id');
        $this->assertSame(json_encode($outside), DB::table('plugin_settings')->where('plugin_id', $recordId)->where('key', 'clientId')->value('value'), 'The key is the plugin\'s own setting: its value is the outside system\'s, looked up as no record here, so the write stands.');
    }

    public function test_a_key_the_manifest_does_not_declare_or_a_value_of_another_type_is_refused_and_nothing_is_stored(): void
    {
        $plugin = $this->plugin($this->placePlugin());
        [$adminId, $as] = $this->person([Permission::SystemPluginSettingEdit]);
        $this->permissions->authorize($adminId, $plugin->id);

        $this->callOperationFromRead('PATCH', '/api/v1/plugins/'.$plugin->id->value.'/settings', ['settings' => ['colour' => 'blue']], $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['settings.colour']]]);
        $this->callOperationFromRead('PATCH', '/api/v1/plugins/'.$plugin->id->value.'/settings', ['settings' => ['retries' => 'three']], $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['settings.retries']]]);
        $this->callOperationFromRead('PATCH', '/api/v1/plugins/'.$plugin->id->value.'/settings', ['settings' => ['fromName' => ['nested' => 'x']]], $as)
            ->assertStatus(400);
        $this->callOperationFromRead('PATCH', '/api/v1/plugins/'.$plugin->id->value.'/settings', ['settings' => [], 'also' => 1], $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['also']]]);
        $this->assertNull(DB::table('plugins')->where('public_id', $plugin->id->value)->value('id'));
    }

    public function test_an_address_that_may_not_be_called_is_refused(): void
    {
        $plugin = $this->plugin($this->placePlugin());
        [$adminId, $as] = $this->person([Permission::SystemPluginSettingEdit]);
        $this->permissions->authorize($adminId, $plugin->id);

        foreach (['http://api.example.com/', 'https://127.0.0.1/', 'https://192.0.2.1/', 'https://user:pass@api.example.com/', 'https://printer.local/'] as $url) {
            $this->callOperationFromRead('PATCH', '/api/v1/plugins/'.$plugin->id->value.'/settings', ['settings' => ['endpoint' => $url]], $as)
                ->assertStatus(422)->assertJsonPath('error.code', 'addressRefused');
        }
    }

    public function test_each_change_asks_for_a_reauthentication_and_another_persons_plugin_is_refused(): void
    {
        $plugin = $this->plugin($this->placePlugin());
        [$adminId, $as] = $this->person([Permission::SystemPluginSettingEdit]);
        [, $other] = $this->person([Permission::SystemPluginSettingEdit]);
        $this->permissions->authorize($adminId, $plugin->id);
        $this->reauthentications->given = false;

        $this->callOperationFromRead('PATCH', '/api/v1/plugins/'.$plugin->id->value.'/settings', ['settings' => ['fromName' => 'x']], $as)
            ->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
        $this->reauthentications->given = true;
        $this->callOperationFromRead('PATCH', '/api/v1/plugins/'.$plugin->id->value.'/settings', ['settings' => ['fromName' => 'x']], $other)->assertStatus(403);
        $this->assertSame('recent', $this->reauthentications->asked[0][0]->value);
    }

    /**
     * Run on a keyring of the test's own from here on: what holds the keyring is made again.
     *
     * @param  Keyring  $keyring  The keyring.
     */
    private function useKeyring(Keyring $keyring): void
    {
        $this->swap(Keyring::class, $keyring);
        $this->app->forgetInstance(PluginRegistry::class);
        $this->app->forgetInstance(PluginDependents::class);
        $this->resetArtisan();
    }

    /**
     * Make the commands again, with what the container holds now.
     */
    private function resetArtisan(): void
    {
        /** @var ConsoleKernel $console The application's own kernel, which the contract names. */
        $console = $this->app->make(Kernel::class);
        $console->setArtisan(null);
    }
}
