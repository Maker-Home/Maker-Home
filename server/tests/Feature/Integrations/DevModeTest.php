<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations;

use App\Contracts\Hooks\OutboundHttp;
use App\Enums\Catalogue\Permission;
use App\Enums\EnvironmentName;
use App\Enums\Integrations\PluginState;
use App\Services\Integrations\PluginRegistry;
use App\Services\Integrations\PluginSettingValues;
use App\Support\Database\RuntimeEnvironment;
use App\Support\Dev\DevLivePlugins;
use App\Support\Integrations\InstalledPlugin;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Tests\Support\Integrations\TestPluginFolders;
use Tests\Support\MemoryLogger;

/**
 * A plugin's dev mode, and one machine allowed a named plugin (docs/design.md OPS-6, D278, D279, R675,
 * R676). Where the site runs decides the setting a manifest names for its dev mode: on a development site
 * it reads as on for every call, in production as off, whatever is stored, and neither lets it be saved
 * the other way; a test run leaves it to the test. A development machine's own list lets a named plugin
 * reach its real outside system there, and production and a test run never read it.
 */
final class DevModeTest extends IntegrationsTestCase
{
    public function test_on_a_development_site_a_plugin_with_a_dev_mode_is_not_held_and_is_put_in_use_in_it(): void
    {
        $name = $this->placeWithDevMode();
        $this->onMachine(EnvironmentName::Local);
        [$adminId, $as] = $this->person([Permission::SystemPluginPageView, Permission::SystemPluginView, Permission::SystemPluginManage]);
        $this->permissions->reach($adminId, $this->plugin($name)->id);

        $read = $this->callOperation('GET', '/api/v1/plugins/'.$this->plugin($name)->id->value, null, $as)->assertStatus(200);
        $this->callOperation('PUT', '/api/v1/plugins/'.$this->plugin($name)->id->value.'/state', ['state' => 'inUse'], $as)
            ->assertStatus(200)->assertJsonPath('sections.0.settings.state', 'inUse')->assertJsonPath('sections.0.settings.devMode', true);

        $this->assertSame([true, null, false, true, false], [
            $read->json('sections.0.settings.fits'), $read->json('sections.0.settings.unfitReason'), $read->json('sections.0.settings.noDevelopmentMode'),
            $read->json('sections.0.settings.devMode'), $read->json('sections.0.settings.allowedOnThisMachine'),
        ]);
        $this->assertSame(['key' => 'sandbox', 'type' => 'boolean', 'description' => 'Whether every call goes to the test account.', 'secret' => false, 'isSet' => true, 'value' => true, 'changeable' => false], $read->json('sections.0.settings.settings.4'), 'The setting reads as on and is not offered to be changed.');
    }

    public function test_on_a_development_site_the_setting_reads_on_for_the_plugin_whatever_is_stored_and_cannot_be_saved_off(): void
    {
        $name = $this->placeWithDevMode();
        $this->enable($name, PluginState::Off, ['sandbox' => false]);
        $this->onMachine(EnvironmentName::Local);
        [$adminId, $as] = $this->person([Permission::SystemPluginChangeKeys]);
        $this->permissions->reach($adminId, $this->plugin($name)->id);

        $refused = $this->callOperation('PUT', '/api/v1/plugins/'.$this->plugin($name)->id->value.'/settings', ['settings' => ['sandbox' => false]], $as)->assertStatus(400);

        $this->assertSame(true, $this->app->make(PluginSettingValues::class)->settingsOf($this->plugin($name))->boolean('sandbox'), 'Every call the plugin makes reads the setting through its context, made from these settings.');
        $this->assertSame('malformed', $refused->json('error.code'));
        $this->assertSame('On this development site the plugin always uses its company\'s test account, so this stays on.', $refused->json('error.fields')['settings.sandbox'] ?? null);
        $this->onMachine(EnvironmentName::Testing);
        $this->assertSame(false, $this->app->make(PluginSettingValues::class)->settingsOf($this->plugin($name))->boolean('sandbox'), 'What was stored is kept as it was.');
    }

    public function test_on_a_production_site_a_stored_on_reads_off_and_cannot_be_saved_on(): void
    {
        $name = $this->placeWithDevMode();
        $this->enable($name, PluginState::Off, ['sandbox' => true]);
        $this->onMachine(EnvironmentName::Production);
        [$adminId, $as] = $this->person([Permission::SystemPluginChangeKeys, Permission::SystemPluginPageView, Permission::SystemPluginView]);
        $this->permissions->reach($adminId, $this->plugin($name)->id);

        $refused = $this->callOperation('PUT', '/api/v1/plugins/'.$this->plugin($name)->id->value.'/settings', ['settings' => ['sandbox' => true]], $as)->assertStatus(400);
        $read = $this->callOperation('GET', '/api/v1/plugins/'.$this->plugin($name)->id->value, null, $as)->assertStatus(200);

        $this->assertSame(false, $this->app->make(PluginSettingValues::class)->settingsOf($this->plugin($name))->boolean('sandbox'));
        $this->assertSame('On this site the plugin never uses its company\'s test account, so this stays off.', $refused->json('error.fields')['settings.sandbox'] ?? null);
        $this->assertSame([false, false, false, false], [$read->json('sections.0.settings.devMode'), $read->json('sections.0.settings.allowedOnThisMachine'), $read->json('sections.0.settings.settings.4.value'), $read->json('sections.0.settings.settings.4.changeable')]);
    }

    public function test_in_a_test_run_the_setting_is_an_ordinary_one(): void
    {
        $name = $this->placeWithDevMode();
        [$adminId, $as] = $this->person([Permission::SystemPluginChangeKeys]);
        $this->permissions->reach($adminId, $this->plugin($name)->id);
        $values = $this->app->make(PluginSettingValues::class);

        $this->callOperation('PUT', '/api/v1/plugins/'.$this->plugin($name)->id->value.'/settings', ['settings' => ['sandbox' => false]], $as)
            ->assertStatus(200)->assertJsonPath('sections.0.settings.devMode', false)->assertJsonPath('sections.0.settings.settings.4.changeable', true);
        $off = $values->settingsOf($this->plugin($name))->boolean('sandbox');
        $this->callOperation('PUT', '/api/v1/plugins/'.$this->plugin($name)->id->value.'/settings', ['settings' => ['sandbox' => true]], $as)->assertStatus(200);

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

    public function test_a_plugin_this_machine_names_is_not_held_and_says_so_and_the_log_names_it(): void
    {
        $named = $this->placePlugin(['services' => [ClockInterface::class, OutboundHttp::class]]);
        $other = $this->placePlugin(['services' => [ClockInterface::class, OutboundHttp::class]]);
        $log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $log);
        $this->app->instance(DevLivePlugins::class, new DevLivePlugins([$named, 'NoSuchPluginHere']));
        $this->onMachine(EnvironmentName::Local);
        [$adminId, $as] = $this->person([Permission::SystemPluginPageView, Permission::SystemPluginView, Permission::SystemPluginManage]);
        $this->permissions->reach($adminId, $this->plugin($named)->id);

        $this->app->make(PluginRegistry::class)->warnOfMachineExceptions();
        $read = $this->callOperation('GET', '/api/v1/plugins/'.$this->plugin($named)->id->value, null, $as)->assertStatus(200);
        $this->callOperation('PUT', '/api/v1/plugins/'.$this->plugin($named)->id->value.'/state', ['state' => 'inUse'], $as)->assertStatus(200);

        $this->assertSame([true, true, false], [$read->json('sections.0.settings.fits'), $read->json('sections.0.settings.allowedOnThisMachine'), $read->json('sections.0.settings.devMode')]);
        $this->assertTrue($this->plugin($other)->heldOnDevelopment, 'A plugin the list does not name is held as before.');
        $warnings = array_values(array_filter($log->entries(), static fn (array $entry): bool => $entry['level'] === 'warning' && $entry['message'] === 'This development site is allowed to use plugins with their real outside systems'));
        $this->assertCount(1, $warnings);
        $this->assertSame(['plugins' => [$named], 'notInstalled' => ['NoSuchPluginHere']], $warnings[0]['context'], 'A name that is no installed plugin is ignored, and the log says so.');
    }

    public function test_production_and_a_test_run_ignore_the_list(): void
    {
        $named = $this->placeWithDevMode();
        $this->enable($named, PluginState::Off, ['sandbox' => true]);
        $log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $log);
        $this->app->instance(DevLivePlugins::class, new DevLivePlugins([$named]));

        foreach ([EnvironmentName::Production, EnvironmentName::Testing] as $environment) {
            $this->onMachine($environment);
            $this->app->make(PluginRegistry::class)->warnOfMachineExceptions();
            $this->assertFalse($this->plugin($named)->allowedOnThisMachine, $environment->value);
        }

        $this->assertSame(false, $this->app->make(PluginSettingValues::class)->settingsOf($this->onMachineAndFind(EnvironmentName::Production, $named))->boolean('sandbox'), 'Production reads the dev mode off even for a name on the list.');
        $this->assertSame([], $log->messages('warning'));
        $this->assertSame([], DevLivePlugins::namesFrom(EnvironmentName::Production, $named), 'Production never reads the variable.');
        $this->assertSame([], DevLivePlugins::namesFrom(EnvironmentName::Testing, $named), 'A test run never reads the variable.');
        $this->assertSame([$named, 'Another'], DevLivePlugins::namesFrom(EnvironmentName::Local, " {$named}, ,Another,{$named}"));
        $this->app->forgetInstance(DevLivePlugins::class);
        $this->assertSame([], $this->app->make(DevLivePlugins::class)->names, 'This test run\'s own configuration names none, whatever its environment holds.');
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
     * Run as a machine of an environment from here on, with the registry made again.
     *
     * @param  EnvironmentName  $environment  The environment.
     */
    private function onMachine(EnvironmentName $environment): void
    {
        $this->app->instance(RuntimeEnvironment::class, new RuntimeEnvironment($environment));
        $this->app->forgetInstance(PluginRegistry::class);
    }

    /**
     * Run as a machine of an environment, and find a plugin there.
     *
     * @param  EnvironmentName  $environment  The environment.
     * @param  string  $name  The plugin's name.
     */
    private function onMachineAndFind(EnvironmentName $environment, string $name): InstalledPlugin
    {
        $this->onMachine($environment);

        return $this->plugin($name);
    }
}
