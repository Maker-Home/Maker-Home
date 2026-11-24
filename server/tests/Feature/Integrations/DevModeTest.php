<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations;

use App\Contracts\Capabilities\ImportSourceInterface;
use App\Contracts\Hooks\OutboundHttp;
use App\Enums\Catalogue\Permission;
use App\Enums\EnvironmentName;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\PluginState;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Services\Integrations\PluginSettingValues;
use App\Support\Database\RuntimeEnvironment;
use App\Support\Integrations\InstalledPlugin;
use Psr\Clock\ClockInterface;
use Tests\ApiTestCase;
use Tests\Support\Integrations\FakeImportSourcePlugin;
use Tests\Support\Integrations\TestPluginFolders;
use Tests\Support\MemoryLogger;

/**
 * A plugin's dev mode (docs/design.md OPS-6, D278, D289, R675). On a development site the setting a
 * manifest names for its dev mode reads as on for every call, whatever is stored, and is not saved off; on
 * a production site and in a test run it is an ordinary setting an admin switches. A
 * manifest may say instead that its dev mode only reads, which only a plugin whose type of work cannot
 * write may say: a development site then uses it as it is, as production does.
 */
final class DevModeTest extends IntegrationsTestCase
{
    /** The words a manifest gives for the credentials of its dev mode. */
    private const string CREDENTIALS = 'Give it only the credentials of a workspace kept for testing.';

    public function test_on_a_development_site_a_plugin_with_a_dev_mode_is_not_held_and_is_put_in_use_in_it(): void
    {
        $name = $this->placeWithDevMode();
        $this->onMachine(EnvironmentName::Local);
        [$adminId, $as] = $this->person([Permission::SystemPluginView, Permission::SystemPluginFaultView, Permission::SystemPluginSettingView, Permission::SystemPluginDisable, Permission::SystemPluginEnable, Permission::SystemPluginTest]);
        $this->permissions->reach($adminId, $this->plugin($name)->id);

        $read = $this->callOperation('GET', '/api/v1/plugins/'.$this->plugin($name)->id->value, null, $as)->assertStatus(200);
        $this->callOperationFromRead('PUT', '/api/v1/plugins/'.$this->plugin($name)->id->value.'/state', ['state' => 'inUse'], $as)
            ->assertStatus(200)->assertJsonPath('sections.0.settings.state', 'inUse')->assertJsonPath('sections.0.settings.devMode', true);

        $this->assertSame([true, null, false, true], [
            $read->json('sections.0.settings.fits'), $read->json('sections.0.settings.unfitReason'), $read->json('sections.0.settings.noDevelopmentMode'),
            $read->json('sections.0.settings.devMode'),
        ]);
        $this->assertSame(['key' => 'sandbox', 'type' => 'boolean', 'description' => 'Whether every call goes to the test account.', 'secret' => false, 'isSet' => true, 'value' => true, 'changeable' => false], ApiTestCase::withoutTags($read->json('sections.0.settings.settings.4')), 'The setting reads as on and is not offered to be changed.');
    }

    public function test_on_a_development_site_the_setting_reads_on_for_the_plugin_whatever_is_stored_and_cannot_be_saved_off(): void
    {
        $name = $this->placeWithDevMode();
        $this->enable($name, PluginState::Off, ['sandbox' => false]);
        $this->onMachine(EnvironmentName::Local);
        [$adminId, $as] = $this->person([Permission::SystemPluginSettingEdit]);
        $this->permissions->reach($adminId, $this->plugin($name)->id);

        $refused = $this->callOperationFromRead('PATCH', '/api/v1/plugins/'.$this->plugin($name)->id->value.'/settings', ['settings' => ['sandbox' => false]], $as)->assertStatus(400);

        $this->assertSame(true, $this->app->make(PluginSettingValues::class)->settingsOf($this->plugin($name))->boolean('sandbox'), 'Every call the plugin makes reads the setting through its context, made from these settings.');
        $this->assertSame('malformed', $refused->json('error.code'));
        $this->assertSame('On this development site the plugin always uses its company\'s test account, so this stays on.', $refused->json('error.fields')['settings.sandbox'] ?? null);
        $this->onMachine(EnvironmentName::Testing);
        $this->assertSame(false, $this->app->make(PluginSettingValues::class)->settingsOf($this->plugin($name))->boolean('sandbox'), 'What was stored is kept as it was.');
    }

    public function test_on_a_production_site_an_admin_switches_the_setting_on_and_off_and_the_plugin_obeys_it(): void
    {
        $name = $this->placeWithDevMode();
        $this->onMachine(EnvironmentName::Production);
        [$adminId, $as] = $this->person([Permission::SystemPluginSettingEdit, Permission::SystemPluginView, Permission::SystemPluginFaultView, Permission::SystemPluginSettingView]);
        $this->permissions->reach($adminId, $this->plugin($name)->id);
        $values = $this->app->make(PluginSettingValues::class);
        $path = '/api/v1/plugins/'.$this->plugin($name)->id->value;

        $before = $this->callOperation('GET', $path, null, $as)->assertStatus(200);
        $this->callOperationFromRead('PATCH', $path.'/settings', ['settings' => ['sandbox' => true]], $as)->assertStatus(200);
        $on = $values->settingsOf($this->plugin($name))->boolean('sandbox');
        $read = $this->callOperation('GET', $path, null, $as)->assertStatus(200);
        $this->callOperationFromRead('PATCH', $path.'/settings', ['settings' => ['sandbox' => false]], $as)->assertStatus(200);

        $this->assertSame([false, null, true], [$before->json('sections.0.settings.settings.4.isSet'), $before->json('sections.0.settings.settings.4.value'), $before->json('sections.0.settings.settings.4.changeable')], 'It starts off, unset, as an ordinary setting.');
        $this->assertSame([true, false], [$on, $values->settingsOf($this->plugin($name))->boolean('sandbox')], 'Every call the plugin makes reads the setting through its context, made from these settings.');
        $this->assertSame([true, true, false], [$read->json('sections.0.settings.settings.4.value'), $read->json('sections.0.settings.settings.4.changeable'), $read->json('sections.0.settings.devMode')]);
    }

    public function test_in_a_test_run_the_setting_is_an_ordinary_one(): void
    {
        $name = $this->placeWithDevMode();
        [$adminId, $as] = $this->person([Permission::SystemPluginSettingEdit]);
        $this->permissions->reach($adminId, $this->plugin($name)->id);
        $values = $this->app->make(PluginSettingValues::class);

        $this->callOperationFromRead('PATCH', '/api/v1/plugins/'.$this->plugin($name)->id->value.'/settings', ['settings' => ['sandbox' => false]], $as)
            ->assertStatus(200)->assertJsonPath('sections.0.settings.devMode', false)->assertJsonPath('sections.0.settings.settings.4.changeable', true);
        $off = $values->settingsOf($this->plugin($name))->boolean('sandbox');
        $this->callOperationFromRead('PATCH', '/api/v1/plugins/'.$this->plugin($name)->id->value.'/settings', ['settings' => ['sandbox' => true]], $as)->assertStatus(200);

        $this->assertSame([false, true], [$off, $values->settingsOf($this->plugin($name))->boolean('sandbox')]);
    }

    public function test_a_manifest_whose_dev_mode_names_no_yes_or_no_setting_of_its_own_does_not_fit(): void
    {
        $text = $this->placeWithDevMode(['devModeSetting' => 'fromName']);
        $missing = $this->placeWithDevMode(['devModeSetting' => 'nothingCalledThis']);
        $notAKey = $this->placeWithDevMode(['devModeSetting' => true]);
        $words = 'It says it has a dev mode, and the setting it names for it is not one of its own yes-or-no settings. Ask its developer for a version that works with this server.';
        $this->onMachine(EnvironmentName::Local);

        $this->assertSame([$words, $words], [$this->plugin($text)->unfit, $this->plugin($missing)->unfit]);
        $this->assertFalse($this->plugin($text)->heldOnDevelopment, 'It does not fit anywhere, which is another reason than the site.');
        $this->assertNotContains($notAKey, array_map(static fn (InstalledPlugin $plugin): string => $plugin->name(), $this->app->make(PluginRegistry::class)->installed()), 'A dev mode that is not named by a key is not read at all.');
    }

    public function test_a_plugin_with_no_dev_mode_is_held_on_a_development_site_as_before(): void
    {
        $name = $this->placePlugin(['services' => [ClockInterface::class, OutboundHttp::class]]);
        $this->onMachine(EnvironmentName::Local);

        $this->assertTrue($this->plugin($name)->heldOnDevelopment);
        $this->assertFalse($this->plugin($name)->devMode());
    }

    public function test_on_a_development_site_a_plugin_whose_dev_mode_only_reads_is_not_held_and_is_used_as_it_is(): void
    {
        $name = $this->placeReadingOnly();
        $this->onMachine(EnvironmentName::Local);
        [$adminId, $as] = $this->person([Permission::SystemPluginView, Permission::SystemPluginFaultView, Permission::SystemPluginSettingView, Permission::SystemPluginDisable, Permission::SystemPluginEnable, Permission::SystemPluginTest]);
        $this->permissions->reach($adminId, $this->plugin($name)->id);

        $read = $this->callOperation('GET', '/api/v1/plugins/'.$this->plugin($name)->id->value, null, $as)->assertStatus(200);
        $this->callOperationFromRead('PUT', '/api/v1/plugins/'.$this->plugin($name)->id->value.'/state', ['state' => 'inUse'], $as)->assertStatus(200);

        $this->assertSame([true, null, false, true], [$read->json('sections.0.settings.fits'), $read->json('sections.0.settings.unfitReason'), $read->json('sections.0.settings.noDevelopmentMode'), $read->json('sections.0.settings.devMode')]);
        $this->assertInstanceOf(ImportSourceInterface::class, $this->app->make(PluginRegistry::class)->importSource($this->plugin($name)), 'It is handed to the import there.');
        $this->assertNull($this->plugin($name)->devModeValue, 'No setting is decided for it: it is used as it is.');
    }

    public function test_on_a_production_site_a_plugin_whose_dev_mode_only_reads_is_used_as_it_is_and_not_in_a_dev_mode(): void
    {
        $name = $this->placeReadingOnly();
        $this->onMachine(EnvironmentName::Production);

        $this->assertNull($this->plugin($name)->unfit);
        $this->assertFalse($this->plugin($name)->devMode());
    }

    public function test_a_plugin_whose_type_of_work_can_write_cannot_say_its_dev_mode_only_reads(): void
    {
        $transport = $this->placePlugin(['services' => [ClockInterface::class, OutboundHttp::class], 'devModeReadsOnly' => true]);
        $notYesOrNo = $this->placeReadingOnly(['devModeReadsOnly' => 'yes']);
        $this->onMachine(EnvironmentName::Local);

        $this->assertSame('It says its dev mode only reads, and the type of work it does can change things at its outside system. Ask its developer for a version that works with this server.', $this->plugin($transport)->unfit);
        $this->assertFalse($this->plugin($transport)->devMode());
        $this->assertNotContains($notYesOrNo, array_map(static fn (InstalledPlugin $plugin): string => $plugin->name(), $this->app->make(PluginRegistry::class)->installed()));
    }

    public function test_of_the_plugins_that_come_with_the_server_only_the_import_source_says_its_dev_mode_only_reads_and_it_fits(): void
    {
        $saying = [];
        foreach ((new PluginFolders([base_path('plugins')], new MemoryLogger))->found() as $found) {
            if ($found->manifest->devModeReadsOnly) {
                $saying[] = [$found->manifest->capability, $found->unfit];
            }
        }

        $this->assertSame([[Capability::ImportSourceInterface, null]], $saying);
    }

    public function test_on_a_development_site_a_plugin_kept_by_the_credentials_given_is_not_held_and_says_which_to_give(): void
    {
        $name = $this->placeByCredentials();
        $this->onMachine(EnvironmentName::Local);
        [$adminId, $as] = $this->person([Permission::SystemPluginView, Permission::SystemPluginFaultView, Permission::SystemPluginSettingView, Permission::SystemPluginDisable, Permission::SystemPluginEnable, Permission::SystemPluginTest]);
        $this->permissions->reach($adminId, $this->plugin($name)->id);

        $read = $this->callOperation('GET', '/api/v1/plugins/'.$this->plugin($name)->id->value, null, $as)->assertStatus(200);
        $this->callOperationFromRead('PUT', '/api/v1/plugins/'.$this->plugin($name)->id->value.'/state', ['state' => 'inUse'], $as)->assertStatus(200);

        $this->assertSame([true, null, false, true, self::CREDENTIALS], [
            $read->json('sections.0.settings.fits'), $read->json('sections.0.settings.unfitReason'), $read->json('sections.0.settings.noDevelopmentMode'),
            $read->json('sections.0.settings.devMode'), $read->json('sections.0.settings.devModeCredentials'),
        ]);
        $this->assertNull($this->plugin($name)->devModeValue, 'Nothing is forced for it.');
        $this->assertSame([true], array_values(array_unique(array_map(static fn (array $setting): bool => $setting['changeable'], (array) $read->json('sections.0.settings.settings')))), 'Every setting stays an admin\'s to give.');
    }

    public function test_production_and_a_test_run_ignore_the_credentials_words(): void
    {
        $name = $this->placeByCredentials();
        [$adminId, $as] = $this->person([Permission::SystemPluginView, Permission::SystemPluginFaultView, Permission::SystemPluginSettingView]);
        $this->permissions->reach($adminId, $this->plugin($name)->id);

        foreach ([EnvironmentName::Production, EnvironmentName::Testing] as $environment) {
            $this->onMachine($environment);
            $read = $this->callOperation('GET', '/api/v1/plugins/'.$this->plugin($name)->id->value, null, $as)->assertStatus(200);
            $this->assertSame([true, false, null], [$read->json('sections.0.settings.fits'), $read->json('sections.0.settings.devMode'), $read->json('sections.0.settings.devModeCredentials')], $environment->value);
        }
    }

    public function test_credentials_words_that_are_not_text_or_a_manifest_that_names_both_ways_are_not_listed(): void
    {
        $number = $this->placeByCredentials(['devModeCredentials' => 5]);
        $blank = $this->placeByCredentials(['devModeCredentials' => '   ']);
        $both = $this->placeWithDevMode(['devModeCredentials' => self::CREDENTIALS]);
        $listed = array_map(static fn (InstalledPlugin $plugin): string => $plugin->name(), $this->app->make(PluginRegistry::class)->installed());

        foreach ([$number, $blank, $both] as $name) {
            $this->assertNotContains($name, $listed);
        }
    }

    /**
     * Place a plugin that may reach an outside system and names a yes-or-no setting as its dev mode.
     *
     * @param  array<string, mixed>  $changes  What differs.
     * @return string Its name.
     */
    private function placeWithDevMode(array $changes = []): string
    {
        $settings = TestPluginFolders::scriptedManifest('Any')['settings'];
        $settings[] = ['key' => 'sandbox', 'type' => 'boolean', 'secret' => false, 'description' => 'Whether every call goes to the test account.'];

        return $this->placePlugin([
            'services' => [ClockInterface::class, OutboundHttp::class],
            'settings' => $settings,
            'devModeSetting' => 'sandbox',
            ...$changes,
        ]);
    }

    /**
     * Place a plugin that may reach an outside system and says in words which credentials a development
     * site is to give it.
     *
     * @param  array<string, mixed>  $changes  What differs.
     * @return string Its name.
     */
    private function placeByCredentials(array $changes = []): string
    {
        return $this->placePlugin(['services' => [ClockInterface::class, OutboundHttp::class], 'devModeCredentials' => self::CREDENTIALS, ...$changes]);
    }

    /**
     * Place an import source that may reach an outside system and says its dev mode only reads.
     *
     * @param  array<string, mixed>  $changes  What differs.
     * @return string Its name.
     */
    private function placeReadingOnly(array $changes = []): string
    {
        return $this->placePlugin([
            'capability' => Capability::ImportSourceInterface->value,
            'contractVersion' => ImportSourceInterface::VERSION,
            'class' => FakeImportSourcePlugin::class,
            'abilities' => [],
            'webhook' => null,
            'services' => [ClockInterface::class, OutboundHttp::class],
            'devModeReadsOnly' => true,
            ...$changes,
        ]);
    }

    /**
     * Run as a machine of an environment from here on, with the registry made again.
     *
     * @param  EnvironmentName  $environment  The environment.
     */
    private function onMachine(EnvironmentName $environment): void
    {
        $this->app->instance(RuntimeEnvironment::class, new RuntimeEnvironment($environment));
        $this->app->forgetInstance(PluginRegistry::class);
    }
}
