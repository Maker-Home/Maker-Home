<?php

declare(strict_types=1);

namespace Tests\Support\Samples;

use App\Contracts\ActorContext;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\PluginState;
use App\Enums\Payments\PaymentPluginUse;
use App\Providers\IntegrationsServiceProvider;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Support\Payments\PaymentsSettings;
use Database\Fixtures\SettingFixture;
use Psr\Log\LoggerInterface;
use Tests\Support\FakeActorContext;

/**
 * For the tests of what the sample set makes through the development payment plugin: the set saves cards
 * through it only where no other payment plugin has a yes in a column of the payment settings, as on a
 * fresh development site (docs/design.md PAY-4). Other tests of the same run leave yeses of their own
 * plugins in the matrix, so such a test sets the matrix to the development plugin alone, as an admin
 * would, before it loads the set. The other plugins stay as they are, on or off.
 */
trait OnlyTheSamplePaymentPlugin
{
    /** The development payment plugin, by its manifest's name. */
    private const string SAMPLE_PAYMENT_PLUGIN = 'SamplePayments';

    /**
     * Read the development plugins' folder as a developer's machine does, and offer the development payment
     * plugin alone ({@see self::offerOnlyTheSamplePaymentPlugin()}).
     */
    private function withTheDevelopmentPlugins(): void
    {
        $development = [base_path(IntegrationsServiceProvider::DEVELOPMENT_PLUGINS)];
        $this->app->instance(PluginFolders::class, new PluginFolders([base_path('plugins'), ...$development], $this->app->make(LoggerInterface::class), $development));
        $this->app->forgetInstance(PluginRegistry::class);
        $this->offerOnlyTheSamplePaymentPlugin();
    }

    /**
     * Set every column of the payment settings to the development payment plugin alone where it is on, and
     * to none where it is off, through the one store every setting is written by.
     */
    private function offerOnlyTheSamplePaymentPlugin(): void
    {
        $ids = [];
        foreach ($this->app->make(PluginRegistry::class)->installed() as $plugin) {
            if ($plugin->manifest->capability === Capability::PaymentInterface && $plugin->manifest->name === self::SAMPLE_PAYMENT_PLUGIN && $plugin->state === PluginState::InUse) {
                $ids[] = $plugin->id->value;
            }
        }
        $matrix = [];
        foreach (PaymentPluginUse::cases() as $use) {
            $matrix[$use->value] = $ids;
        }
        $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), fn (): array => $this->app->make(SettingFixture::class)->set(PaymentsSettings::PLUGIN_USES, $matrix));
    }
}
