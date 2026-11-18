<?php

declare(strict_types=1);

namespace Tests\Support\Samples;

use App\Contracts\ActorContext;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\PluginState;
use App\Services\Integrations\PluginAdministration;
use App\Services\Integrations\PluginRegistry;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Assert;
use Tests\Support\FakeActorContext;

/**
 * For the tests of what the sample set makes through the development payment plugin: the set puts it in
 * use only where no other payment plugin is, as on a fresh development site. Other tests of the same run
 * leave payment plugins of theirs in use, so such a test winds those down, as an admin would, before it
 * loads the set: a plugin closing takes on nothing new, and what it still serves is left to it.
 */
trait OnlyTheSamplePaymentPlugin
{
    /** The development payment plugin, by its manifest's name. */
    private const string SAMPLE_PAYMENT_PLUGIN = 'SamplePayments';

    /**
     * Wind down every payment plugin in use but the development one, through the service the operations use.
     */
    private function windDownOtherPaymentPlugins(): void
    {
        $administration = $this->app->make(PluginAdministration::class);
        foreach ($this->app->make(PluginRegistry::class)->installed() as $plugin) {
            if ($plugin->manifest->capability !== Capability::PaymentInterface || $plugin->manifest->name === self::SAMPLE_PAYMENT_PLUGIN || $plugin->state !== PluginState::InUse) {
                continue;
            }
            $changed = $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), static fn (): mixed => DB::transaction(static fn (): mixed => $administration->changeState($plugin, PluginState::Closing)));
            Assert::assertNotInstanceOf(Refusal::class, $changed, 'Another payment plugin could not be wound down: '.$plugin->manifest->name.' '.($changed instanceof Refusal ? $changed->message : ''));
        }
        $this->app->forgetInstance(PluginRegistry::class);
    }
}
