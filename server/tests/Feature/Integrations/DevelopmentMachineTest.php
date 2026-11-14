<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations;

use App\Contracts\Capabilities\MessageTransport;
use App\Contracts\Hooks\OutboundHttp;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\EnvironmentName;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\ProviderState;
use App\Services\Integrations\ProviderFolders;
use App\Services\Integrations\ProviderRegistry;
use App\Support\Database\RuntimeEnvironment;
use App\Support\Integrations\InstalledProvider;
use App\Support\Refusal;
use Psr\Clock\ClockInterface;

/**
 * A developer's machine runs on fake providers (docs/design.md OPS-6, INT-5): the development providers
 * are listed there and nowhere else, and any other provider, unless its manifest declares it local and
 * names no way out, cannot be enabled there, and is handed to nothing even if it was enabled before.
 */
final class DevelopmentMachineTest extends IntegrationsTestCase
{
    public function test_a_provider_that_reaches_an_outside_system_is_refused_on_a_developers_machine(): void
    {
        $outside = $this->placeProvider(['services' => [ClockInterface::class, OutboundHttp::class]]);
        $inside = $this->placeProvider(['local' => true]);
        $this->onMachine(EnvironmentName::Local);
        [$adminId, $as] = $this->person([Permission::SystemProviderManage]);
        $this->permissions->reach($adminId, $this->provider($outside)->id);
        $this->permissions->reach($adminId, $this->provider($inside)->id);

        $this->callOperation('PUT', '/api/v1/providers/'.$this->provider($outside)->id->value.'/state', ['state' => 'inUse'], $as)
            ->assertStatus(422)->assertJsonPath('error.code', 'realSystemInDevelopment');
        $this->callOperation('PUT', '/api/v1/providers/'.$this->provider($inside)->id->value.'/state', ['state' => 'inUse'], $as)
            ->assertStatus(200)->assertJsonPath('state', 'inUse');
        $this->assertSame(ProviderState::Off, $this->provider($outside)->state);
    }

    public function test_a_provider_that_names_no_way_out_is_held_unless_it_declares_itself_local(): void
    {
        $silent = $this->placeProvider();
        $claimsLocal = $this->placeProvider(['local' => true, 'services' => [ClockInterface::class, OutboundHttp::class]]);
        $this->enable($silent);
        $this->onMachine(EnvironmentName::Local);
        $registry = $this->app->make(ProviderRegistry::class);

        $handed = $registry->messageTransport($this->provider($silent));

        $this->assertInstanceOf(Refusal::class, $handed, 'A provider may reach out by a way its manifest does not name, such as a library of its own.');
        $this->assertSame(RefusalCode::RealSystemInDevelopment, $handed->code);
        $this->assertSame(RefusalCode::RealSystemInDevelopment, $this->refusalOf($this->provider($claimsLocal)->fits()), 'Declaring itself local does not let a provider that names a way out run.');
        $this->assertNotContains($silent, array_map(static fn (InstalledProvider $provider): string => $provider->name(), $registry->ofCapability(Capability::MessageTransport)));
    }

    public function test_a_manifest_that_says_local_as_anything_but_yes_or_no_is_not_listed(): void
    {
        $name = $this->placeProvider(['local' => 'yes']);

        $this->assertNotContains($name, array_map(static fn (InstalledProvider $provider): string => $provider->name(), $this->app->make(ProviderRegistry::class)->installed()));
    }

    public function test_one_enabled_before_is_handed_to_nothing_on_a_developers_machine(): void
    {
        $name = $this->placeProvider(['services' => [ClockInterface::class, OutboundHttp::class]]);
        $this->enable($name);
        $this->assertInstanceOf(MessageTransport::class, $this->app->make(ProviderRegistry::class)->messageTransport($this->provider($name)));

        $this->onMachine(EnvironmentName::Local);
        $registry = $this->app->make(ProviderRegistry::class);
        $handed = $registry->messageTransport($this->provider($name));

        $this->assertInstanceOf(Refusal::class, $handed);
        $this->assertSame(RefusalCode::RealSystemInDevelopment, $handed->code);
        $this->assertNotContains($name, array_map(static fn (InstalledProvider $provider): string => $provider->name(), $registry->ofCapability(Capability::MessageTransport)));
    }

    public function test_the_development_providers_are_listed_on_a_developers_machine_and_nowhere_else(): void
    {
        $this->useConfiguredFolders(EnvironmentName::Testing);
        $elsewhere = array_map(static fn (InstalledProvider $provider): string => $provider->name(), $this->app->make(ProviderRegistry::class)->installed());
        $this->useConfiguredFolders(EnvironmentName::Production);
        $production = array_map(static fn (InstalledProvider $provider): string => $provider->name(), $this->app->make(ProviderRegistry::class)->installed());
        $this->useConfiguredFolders(EnvironmentName::Local);
        $development = null;
        foreach ($this->app->make(ProviderRegistry::class)->installed() as $provider) {
            if ($provider->name() === 'DevelopmentMail') {
                $development = $provider;
            }
        }

        $this->assertNotContains('DevelopmentMail', $elsewhere);
        $this->assertNotContains('DevelopmentMail', $production);
        $this->assertNotNull($development);
        $this->assertNull($development->unfit, 'It reaches nothing outside the machine, so it fits there.');
        $this->assertSame(Capability::MessageTransport, $development->manifest->capability);
    }

    /**
     * The code of what a provider's fit answered, failing the test where it fits.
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
        $this->app->forgetInstance(ProviderRegistry::class);
    }

    /**
     * Read the provider folders as the integrations part configures them for an environment, in place of
     * the test's own.
     *
     * @param  EnvironmentName  $environment  The environment.
     */
    private function useConfiguredFolders(EnvironmentName $environment): void
    {
        $this->onMachine($environment);
        $this->app->forgetInstance(ProviderFolders::class);
    }
}
