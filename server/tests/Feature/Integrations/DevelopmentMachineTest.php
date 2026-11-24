<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations;

use App\Contracts\Capabilities\MessageTransportInterface;
use App\Contracts\Hooks\OutboundHttp;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\EnvironmentName;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\PluginState;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Support\Database\RuntimeEnvironment;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;
use Psr\Clock\ClockInterface;

/**
 * A developer's machine runs on fake plugins (docs/design.md OPS-6, INT-5): the development plugins
 * are listed there and nowhere else, and any other plugin, unless its manifest declares it local and
 * names no way out, cannot be enabled there, and is handed to nothing even if it was enabled before.
 */
final class DevelopmentMachineTest extends IntegrationsTestCase
{
    public function test_a_plugin_that_reaches_an_outside_system_is_refused_on_a_developers_machine(): void
    {
        $outside = $this->placePlugin(['services' => [ClockInterface::class, OutboundHttp::class]]);
        $inside = $this->placePlugin(['local' => true]);
        $this->onMachine(EnvironmentName::Local);
        [$adminId, $as] = $this->person([Permission::SystemPluginDisable, Permission::SystemPluginEnable, Permission::SystemPluginTest]);
        $this->permissions->reach($adminId, $this->plugin($outside)->id);
        $this->permissions->reach($adminId, $this->plugin($inside)->id);

        $this->callOperationFromRead('PUT', '/api/v1/plugins/'.$this->plugin($outside)->id->value.'/state', ['state' => 'inUse'], $as)
            ->assertStatus(422)->assertJsonPath('error.code', 'realSystemInDevelopment');
        $this->callOperationFromRead('PUT', '/api/v1/plugins/'.$this->plugin($inside)->id->value.'/state', ['state' => 'inUse'], $as)
            ->assertStatus(200)->assertJsonPath('sections.0.settings.state', 'inUse');
        $this->assertSame(PluginState::Off, $this->plugin($outside)->state);
    }

    public function test_a_plugin_held_back_on_a_developers_machine_says_in_plain_words_that_it_has_no_dev_mode(): void
    {
        $outside = $this->placePlugin(['services' => [ClockInterface::class, OutboundHttp::class]]);
        $this->onMachine(EnvironmentName::Local);
        [$adminId, $as] = $this->person([Permission::SystemPluginView, Permission::SystemPluginFaultView, Permission::SystemPluginSettingView, Permission::SystemPluginDisable, Permission::SystemPluginEnable, Permission::SystemPluginTest]);
        $this->permissions->reach($adminId, $this->plugin($outside)->id);
        $words = 'No dev mode available. This plugin\'s developer did not give it a mode for development sites, so it is not used on this one. On a real server it is used as its state says.';

        $read = $this->callOperation('GET', '/api/v1/plugins/'.$this->plugin($outside)->id->value, null, $as)->assertStatus(200);
        $refused = $this->callOperationFromRead('PUT', '/api/v1/plugins/'.$this->plugin($outside)->id->value.'/state', ['state' => 'inUse'], $as)->assertStatus(422);

        $this->assertSame([false, $words, true], [$read->json('sections.0.settings.fits'), $read->json('sections.0.settings.unfitReason'), $read->json('sections.0.settings.noDevelopmentMode')]);
        $this->assertSame("No dev mode available: the plugin {$outside} is not used on this development site.", $refused->json('error.message'));
        foreach ([(string) $read->json('sections.0.settings.unfitReason'), (string) $refused->json('error.message')] as $said) {
            $this->assertDoesNotMatchRegularExpression('/[A-Z]{2,}-\d+|handed to nothing|does not fit|whatever its state says|fake plugins/', $said, 'An admin reads no requirement id and none of the old jargon.');
        }
    }

    public function test_a_plugin_that_names_no_way_out_is_held_unless_it_declares_itself_local(): void
    {
        $silent = $this->placePlugin();
        $claimsLocal = $this->placePlugin(['local' => true, 'services' => [ClockInterface::class, OutboundHttp::class]]);
        $this->enable($silent);
        $this->onMachine(EnvironmentName::Local);
        $registry = $this->app->make(PluginRegistry::class);

        $handed = $registry->messageTransport($this->plugin($silent));

        $this->assertInstanceOf(Refusal::class, $handed, 'A plugin may reach out by a way its manifest does not name, such as a library of its own.');
        $this->assertSame(RefusalCode::RealSystemInDevelopment, $handed->code);
        $this->assertSame(RefusalCode::RealSystemInDevelopment, $this->refusalOf($this->plugin($claimsLocal)->fits()), 'Declaring itself local does not let a plugin that names a way out run.');
        $this->assertNotContains($silent, array_map(static fn (InstalledPlugin $plugin): string => $plugin->name(), $registry->ofCapability(Capability::MessageTransportInterface)));
    }

    public function test_a_manifest_that_says_local_as_anything_but_yes_or_no_is_not_listed(): void
    {
        $name = $this->placePlugin(['local' => 'yes']);

        $this->assertNotContains($name, array_map(static fn (InstalledPlugin $plugin): string => $plugin->name(), $this->app->make(PluginRegistry::class)->installed()));
    }

    public function test_one_enabled_before_is_handed_to_nothing_on_a_developers_machine(): void
    {
        $name = $this->placePlugin(['services' => [ClockInterface::class, OutboundHttp::class]]);
        $this->enable($name);
        $this->assertInstanceOf(MessageTransportInterface::class, $this->app->make(PluginRegistry::class)->messageTransport($this->plugin($name)));

        $this->onMachine(EnvironmentName::Local);
        $registry = $this->app->make(PluginRegistry::class);
        $handed = $registry->messageTransport($this->plugin($name));

        $this->assertInstanceOf(Refusal::class, $handed);
        $this->assertSame(RefusalCode::RealSystemInDevelopment, $handed->code);
        $this->assertNotContains($name, array_map(static fn (InstalledPlugin $plugin): string => $plugin->name(), $registry->ofCapability(Capability::MessageTransportInterface)));
    }

    public function test_the_development_plugins_are_listed_on_a_developers_machine_and_nowhere_else(): void
    {
        $this->useConfiguredFolders(EnvironmentName::Testing);
        $elsewhere = array_map(static fn (InstalledPlugin $plugin): string => $plugin->name(), $this->app->make(PluginRegistry::class)->installed());
        $this->useConfiguredFolders(EnvironmentName::Production);
        $production = array_map(static fn (InstalledPlugin $plugin): string => $plugin->name(), $this->app->make(PluginRegistry::class)->installed());
        $this->useConfiguredFolders(EnvironmentName::Local);
        $development = null;
        foreach ($this->app->make(PluginRegistry::class)->installed() as $plugin) {
            if ($plugin->name() === 'DevelopmentMail') {
                $development = $plugin;
            }
        }

        $listed = array_map(static fn (InstalledPlugin $plugin): string => $plugin->name(), $this->app->make(PluginRegistry::class)->installed());
        foreach (['DevelopmentMail', 'SamplePayments', 'SamplePaymentsTwo'] as $name) {
            $this->assertNotContains($name, $elsewhere);
            $this->assertNotContains($name, $production);
            $this->assertContains($name, $listed);
        }
        $this->assertNotNull($development);
        $this->assertNull($development->unfit, 'It reaches nothing outside the machine, so it fits there.');
        $this->assertSame(Capability::MessageTransportInterface, $development->manifest->capability);
    }

    /**
     * The code of what a plugin's fit answered, failing the test where it fits.
     *
     * @param  true|Refusal  $fits  What it answered.
     */
    private function refusalOf(true|Refusal $fits): RefusalCode
    {
        $this->assertInstanceOf(Refusal::class, $fits);

        return $fits->code;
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
     * Read the plugin folders as the integrations part configures them for an environment, in place of
     * the test's own.
     *
     * @param  EnvironmentName  $environment  The environment.
     */
    private function useConfiguredFolders(EnvironmentName $environment): void
    {
        $this->onMachine($environment);
        $this->app->forgetInstance(PluginFolders::class);
    }
}
