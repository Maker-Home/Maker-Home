<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations;

use App\Contracts\ActorContext;
use App\Contracts\Capabilities\TextReplies;
use App\Contracts\Hooks\OutboundHttp;
use App\Enums\EnvironmentName;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRecords;
use App\Services\Integrations\PluginRegistry;
use App\Support\Database\RuntimeEnvironment;
use Psr\Clock\ClockInterface;
use Tests\Support\Integrations\TestPluginFolders;

/**
 * `mh plugins waiting` (docs/design.md INT-12, OPS-6): after an update it names each plugin in use that
 * the registry hands to nothing, because the update left it built for another version of its interface,
 * naming what does not fit, or because this is a developer's machine, and it fails while any does. A
 * plugin whose manifest the update changed and that still fits waits for nothing.
 */
final class PluginsWaitingCommandTest extends IntegrationsTestCase
{
    public function test_a_plugin_in_use_whose_manifest_an_update_changed_waits_for_nothing(): void
    {
        $plugin = $this->enable($this->placePlugin());
        $this->updateManifest($plugin->name(), ['version' => '2.0.0', 'abilities' => ['carriesEmail', 'carriesText']]);

        TestPluginFolders::switchOffTheGone($this->app->make(PluginFolders::class), $this->app->make(PluginRecords::class), $this->app->make(ActorContext::class));

        [$exit, $output] = $this->runCommand('mh:plugins:waiting');

        $this->assertSame(0, $exit, $output);
        $this->assertStringNotContainsString($plugin->name(), $output);
    }

    public function test_a_plugin_in_use_that_an_update_left_unfit_is_named_with_why(): void
    {
        $otherVersion = $this->enable($this->placePlugin());
        $namesTooMuch = $this->enable($this->placePlugin());
        $this->updateManifest($otherVersion->name(), ['contractVersion' => '9']);
        $this->updateManifest($namesTooMuch->name(), ['services' => [ClockInterface::class, TextReplies::class]]);

        [$exit, $output] = $this->runCommand('mh:plugins:waiting');

        $this->assertSame(1, $exit, $output);
        $this->assertStringContainsString($otherVersion->name().' (inUse): ', $output);
        $this->assertStringContainsString($namesTooMuch->name().' (inUse): Its manifest names the taker of text replies', $output);
    }

    public function test_a_plugin_in_use_held_back_on_a_developers_machine_is_named(): void
    {
        $held = $this->enable($this->placePlugin(['services' => [ClockInterface::class, OutboundHttp::class]]));
        $this->app->instance(RuntimeEnvironment::class, new RuntimeEnvironment(EnvironmentName::Local));
        $this->app->forgetInstance(PluginRegistry::class);

        [$exit, $output] = $this->runCommand('mh:plugins:waiting');

        $this->assertSame(1, $exit, $output);
        $this->assertStringContainsString($held->name().' (inUse): No dev mode available.', $output);
    }
}
