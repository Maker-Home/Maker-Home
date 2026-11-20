<?php

declare(strict_types=1);

namespace Tests\Feature\Files;

use App\Enums\Integrations\PluginState;
use App\Support\Files\FilesSettings;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Settings\SettingChecks;

/**
 * The setting that names the storage plugin new files are kept at (docs/design.md INT-13, INT-15, R213,
 * R220): it takes nothing but empty or the id of a storage plugin in use that fits, so a plugin that is
 * off, wound down, waiting for an update or not there is refused as it is saved, and a value already
 * stored that names one is listed by `mh plugins waiting`.
 */
final class StoragePluginSettingTest extends FilesTestCase
{
    public function test_the_setting_takes_only_empty_or_a_storage_plugin_in_use_that_fits(): void
    {
        $checks = $this->app->make(SettingChecks::class);
        $off = $this->placeStorage($this->newFolder('off'));
        $off = $this->changed($off, PluginState::Off);
        $closing = $this->changed($this->placeStorage($this->newFolder('closing')), PluginState::Closing);
        $historyOnly = $this->changed($this->placeStorage($this->newFolder('history')), PluginState::HistoryOnly);
        $unfit = $this->placeStorage($this->newFolder('unfit'));
        $manifest = (new \ReflectionProperty(FilesTestCase::class, 'pluginRoot'))->getValue($this).'/'.$unfit->name().'/manifest.json';
        file_put_contents($manifest, (string) json_encode([...(array) json_decode((string) file_get_contents($manifest), true), 'contractVersion' => '9'], JSON_UNESCAPED_SLASHES));
        $this->placeStorage($this->newFolder('reread'));

        $this->assertNull($checks->problem(FilesSettings::PLUGIN, ''));
        $this->assertNull($checks->problem(FilesSettings::PLUGIN, $this->storage->id->value), 'Put in use first, then named.');
        $this->assertStringContainsString('put it in use first', (string) $checks->problem(FilesSettings::PLUGIN, $off->id->value));
        $this->assertStringContainsString('is closing', (string) $checks->problem(FilesSettings::PLUGIN, $closing->id->value));
        $this->assertStringContainsString('is historyOnly', (string) $checks->problem(FilesSettings::PLUGIN, $historyOnly->id->value));
        $this->assertStringContainsString('does not fit', (string) $checks->problem(FilesSettings::PLUGIN, $unfit->id->value));
        $this->assertSame('No installed storage plugin has this id.', $checks->problem(FilesSettings::PLUGIN, $this->ids->next()->value));
        $this->assertNotNull($checks->problem(FilesSettings::PLUGIN, 'not an id'));
    }

    public function test_a_stored_value_that_names_a_storage_plugin_wound_down_is_listed_by_the_check_of_waiting_plugins(): void
    {
        $other = $this->placeStorage($this->newFolder('other'));
        $closing = $this->changed($other, PluginState::Closing);
        $this->settings->set(FilesSettings::PLUGIN, $closing->id->value);

        [$exit, $output] = $this->runCommand('mh:plugins:waiting');
        $this->settings->set(FilesSettings::PLUGIN, $this->storage->id->value);
        [, $outputAfter] = $this->runCommand('mh:plugins:waiting');

        $this->assertSame(1, $exit, $output);
        $this->assertStringContainsString('The setting '.FilesSettings::PLUGIN.": The storage plugin {$closing->name()} is closing", $output);
        $this->assertStringNotContainsString('The setting '.FilesSettings::PLUGIN, $outputAfter);
    }

    /**
     * Give a plugin a state, which must be given.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     * @param  PluginState  $state  The state.
     */
    private function changed(InstalledPlugin $plugin, PluginState $state): InstalledPlugin
    {
        $changed = $this->changeState($plugin, $state);
        $this->assertInstanceOf(InstalledPlugin::class, $changed);

        return $changed;
    }
}
