<?php

declare(strict_types=1);

namespace Plugins\QuickBooks\Tests;

use App\Contracts\Capabilities\AccountingExporterInterface;
use App\Contracts\Capabilities\OAuthConnector;
use App\Contracts\Capabilities\PluginContext;
use App\Contracts\Capabilities\PluginSettings;
use App\Contracts\Capabilities\SettingOptions;
use App\Services\Integrations\PluginFolders;
use Plugins\QuickBooks\QuickBooksApi;
use Plugins\QuickBooks\QuickBooksPlugin;
use Tests\Support\Integrations\MemoryPluginStore;
use Tests\TestCase;

/**
 * The QuickBooks plugin is made by the application's container as the registry makes it (docs/design.md
 * INT-6, SEC-25): from its context and the services its manifest names, and it is an accounting plugin,
 * connected by OAuth, whose settings are picked from its lists.
 */
final class QuickBooksMadeByContainerTest extends TestCase
{
    /**
     * The container makes it from its context.
     */
    public function test_the_container_makes_it_from_its_context(): void
    {
        $made = $this->app->make(QuickBooksPlugin::class, ['context' => new PluginContext('QuickBooks', new PluginSettings([]), new MemoryPluginStore)]);

        $this->assertInstanceOf(AccountingExporterInterface::class, $made);
        $this->assertInstanceOf(OAuthConnector::class, $made);
        $this->assertInstanceOf(SettingOptions::class, $made);
        $this->assertContains(QuickBooksApi::class, PluginFolders::classesOf(QuickBooksPlugin::class), 'The API is handed the plugin\'s own HTTP client.');
    }
}
