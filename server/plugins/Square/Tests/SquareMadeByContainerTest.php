<?php

declare(strict_types=1);

namespace Plugins\Square\Tests;

use App\Contracts\Capabilities\PaymentInterface;
use App\Contracts\Capabilities\PluginContext;
use App\Contracts\Capabilities\PluginSettings;
use App\Contracts\Capabilities\WebhookReceiver;
use App\Services\Integrations\PluginFolders;
use Plugins\Square\SquareApi;
use Plugins\Square\SquarePlugin;
use Plugins\Square\SquareReading;
use Plugins\Square\SquareSdk;
use Tests\Support\Integrations\MemoryPluginStore;
use Tests\TestCase;

/**
 * The Square plugin is made by the application's container as the registry makes it (docs/design.md
 * INT-6, SEC-25): from its context and the services its manifest names, with every class of its own that
 * a constructor takes among those the registry gives its own HTTP client.
 */
final class SquareMadeByContainerTest extends TestCase
{
    /**
     * The container makes it from its context, and it is both a payment plugin and a receiver.
     */
    public function test_the_container_makes_it_from_its_context_and_it_is_both_a_payment_plugin_and_a_receiver(): void
    {
        $made = $this->app->make(SquarePlugin::class, ['context' => new PluginContext('Square', new PluginSettings([]), new MemoryPluginStore)]);

        $this->assertInstanceOf(PaymentInterface::class, $made);
        $this->assertInstanceOf(WebhookReceiver::class, $made);
        $this->assertContains(SquareSdk::class, PluginFolders::classesOf(SquarePlugin::class), 'The SDK is handed the plugin\'s own HTTP client.');
        $this->assertContains(SquareApi::class, PluginFolders::classesOf(SquarePlugin::class));
        $this->assertContains(SquareReading::class, PluginFolders::classesOf(SquarePlugin::class));
    }
}
