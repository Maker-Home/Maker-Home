<?php

declare(strict_types=1);

namespace Tests\Feature\Search;

use App\Enums\Integrations\PluginState;
use App\Services\Integrations\PluginAdministration;
use App\Services\Integrations\PluginRegistry;
use App\Services\Integrations\PluginSettingValues;
use App\Support\Integrations\InstalledPlugin;
use Illuminate\Support\Facades\DB;
use Tests\Support\TableText;

/**
 * `mh search make-key` (docs/design.md ADM-13, SEC-4, OPS-31): the server's own key is made by the search
 * plugin, in use or not yet, from the engine's first key, through the guard, and kept as the plugin's one secret
 * setting, encrypted, for the person `--for` names; neither key is printed or kept in the clear, and it
 * is refused without a person, off a terminal, for a plugin that says nowhere to keep it, between two that
 * make one, and while the engine is down.
 */
final class MakeKeyCommandTest extends SearchTestCase
{
    private const string FIRST_KEY = 'firstKeyOfTheEngine7Qx2Lm9Vb4';

    public function test_the_key_is_made_through_the_plugin_and_kept_as_its_secret_and_neither_key_is_shown(): void
    {
        $plugin = $this->keyMaker();
        $for = $this->people->person();
        $narrow = 'fakeNarrow'.substr(hash('sha256', 'narrow'.self::FIRST_KEY), 0, 24);

        [$several, $name] = $this->runCommand('mh:search:make-key', ['--for' => $for->public_id], self::FIRST_KEY."\n");
        [$exit, $output] = $this->runCommand('mh:search:make-key', ['--for' => $for->public_id, '--plugin' => $plugin->id->value], self::FIRST_KEY."\n");

        $this->assertSame(1, $several);
        $this->assertStringContainsString('name one with --plugin', $name);
        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('now calls the engine with a key of its own', $output);
        $this->assertSame($narrow, $this->app->make(PluginSettingValues::class)->settingsOf($this->installed($plugin))->text('engineKey'), 'Kept as the plugin\'s secret setting.');
        $this->assertStringNotContainsString($narrow, $output);
        $this->assertStringNotContainsString(self::FIRST_KEY, $output);
        $this->assertFalse(TableText::anyHolds(['plugin_settings', 'audit_entries', 'log_entries'], $narrow), 'The key is kept encrypted, and in no entry.');
        $this->assertFalse(TableText::anyHolds(['plugin_settings', 'audit_entries', 'log_entries'], self::FIRST_KEY), 'The first key is kept nowhere.');
    }

    public function test_it_is_refused_without_a_person_off_a_terminal_for_a_plugin_that_makes_no_key_and_while_the_engine_is_down(): void
    {
        $for = $this->people->person();
        [$noFor] = $this->runCommand('mh:search:make-key', [], self::FIRST_KEY."\n");
        [$noKeyMaker, $plain] = $this->runCommand('mh:search:make-key', ['--for' => $for->public_id], self::FIRST_KEY."\n");
        $plugin = $this->keyMaker();
        [$offTerminal, $terminal] = $this->runCommand('mh:search:make-key', ['--for' => $for->public_id, '--plugin' => $plugin->id->value]);
        $this->engine->breakDown();
        [$down, $notMade] = $this->runCommand('mh:search:make-key', ['--for' => $for->public_id, '--plugin' => $plugin->id->value], self::FIRST_KEY."\n");

        $this->assertSame([1, 1, 1, 1], [$noFor, $noKeyMaker, $offTerminal, $down]);
        $this->assertStringContainsString('does not say where it keeps the key it makes', $plain);
        $this->assertStringContainsString('run this on one', $terminal);
        $this->assertStringContainsString('The key could not be made', $notMade);
        $this->assertNull($this->app->make(PluginSettingValues::class)->settingsOf($this->installed($plugin))->text('engineKey'), 'Nothing is kept.');
    }

    public function test_a_plugin_not_yet_in_use_has_its_key_made_so_that_it_can_be_put_in_use(): void
    {
        $plugin = $this->keyMaker();
        $installed = $this->installed($plugin);
        DB::transaction(fn (): mixed => $this->app->make(PluginAdministration::class)->changeState($installed, PluginState::Off));
        $this->readFolders();

        [$exit, $output] = $this->runCommand('mh:search:make-key', ['--for' => $this->people->person()->public_id, '--plugin' => $plugin->id->value], self::FIRST_KEY."\n");

        $this->assertSame(0, $exit, $output);
        $this->assertNotNull($this->app->make(PluginSettingValues::class)->settingsOf($this->installed($plugin))->text('engineKey'));
    }

    /**
     * Put in use a fake search plugin that declares one secret setting for the key it makes.
     */
    private function keyMaker(): InstalledPlugin
    {
        return $this->placeInUse(['settings' => [['key' => 'engineKey', 'type' => 'text', 'secret' => true, 'description' => 'The key it calls the engine with.']]]);
    }

    /**
     * A plugin as the registry reads it now.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     */
    private function installed(InstalledPlugin $plugin): InstalledPlugin
    {
        $found = $this->app->make(PluginRegistry::class)->find($plugin->id->value);
        $this->assertNotNull($found);

        return $found;
    }
}
