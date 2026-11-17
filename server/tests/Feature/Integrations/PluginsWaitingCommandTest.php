<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations;

use App\Contracts\ActorContext;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRecords;
use Tests\Support\Integrations\TestPluginFolders;

/**
 * `mh plugins waiting` (docs/design.md INT-12, SEC-25): after an update it names each plugin in use
 * whose folder changed, which the registry hands to nothing until an admin gives it its state again, and
 * it fails while any does.
 */
final class PluginsWaitingCommandTest extends IntegrationsTestCase
{
    public function test_a_plugin_in_use_whose_folder_changed_is_named_with_why_and_one_that_is_off_is_not(): void
    {
        $changed = $this->enable($this->placePlugin());
        $off = $this->plugin($this->placePlugin());
        foreach ([$changed, $off] as $plugin) {
            $manifest = $this->folders->root.'/'.$plugin->name().'/manifest.json';
            file_put_contents($manifest, str_replace('"1.0.0"', '"2.0.0"', (string) file_get_contents($manifest)));
        }
        $this->placePlugin();

        [$exit, $output] = $this->runCommand('mh:plugins:waiting');

        $this->assertSame(1, $exit, $output);
        $this->assertStringContainsString($changed->name().' (inUse): It was updated (version 1.0.0 before, 2.0.0 now), and an admin has not approved the update yet.', $output);
        $this->assertStringNotContainsString($off->name(), $output, 'A plugin that is off waits for nothing.');
    }

    public function test_a_plugin_whose_files_changed_and_whose_version_did_not_is_named_without_two_equal_versions(): void
    {
        $changed = $this->enable($this->placePlugin());
        $manifest = $this->folders->root.'/'.$changed->name().'/manifest.json';
        file_put_contents($manifest, (string) file_get_contents($manifest)."\n");
        $this->placePlugin();

        [$exit, $output] = $this->runCommand('mh:plugins:waiting');

        $this->assertSame(1, $exit, $output);
        $this->assertStringContainsString($changed->name().' (inUse): Its files changed since it was approved, and an admin has not approved the update yet.', $output);
        $this->assertStringNotContainsString('1.0.0 before', $output);
    }

    public function test_it_succeeds_once_an_admin_has_accepted_the_update(): void
    {
        $plugin = $this->enable($this->placePlugin());
        $manifest = $this->folders->root.'/'.$plugin->name().'/manifest.json';
        file_put_contents($manifest, str_replace('"1.0.0"', '"2.0.0"', (string) file_get_contents($manifest)));
        $this->placePlugin();
        $this->enable($plugin->name());

        TestPluginFolders::switchOffTheGone($this->app->make(PluginFolders::class), $this->app->make(PluginRecords::class), $this->app->make(ActorContext::class));

        [$exit, $output] = $this->runCommand('mh:plugins:waiting');

        $this->assertSame(0, $exit, $output);
        $this->assertStringNotContainsString($plugin->name(), $output);
    }
}
