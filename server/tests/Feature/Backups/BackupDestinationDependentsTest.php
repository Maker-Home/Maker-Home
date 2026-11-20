<?php

declare(strict_types=1);

namespace Tests\Feature\Backups;

use App\Contracts\ActorContext;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\PluginState;
use App\Services\Backups\BackupDestinations;
use App\Services\Integrations\PluginAdministration;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Support\Backups\BackupSettings;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;
use App\Support\Settings\SettingChecks;
use Illuminate\Support\Facades\DB;
use Plugins\FolderBackup\FolderBackupDestination;
use Tests\Support\FakeActorContext;

/**
 * The destination backups go to still depends on being there (docs/design.md INT-15, OPS-34): it is
 * neither wound down nor switched off while the setting names it, or names none and it is the one
 * destination in use, one an update changed included, since an update pauses nothing; and the setting
 * names only a destination in use.
 */
final class BackupDestinationDependentsTest extends BackupsTestCase
{
    public function test_the_destination_backups_go_to_is_neither_wound_down_nor_switched_off_until_they_go_elsewhere(): void
    {
        $other = $this->newFolder('other');
        touch($other.'/'.FolderBackupDestination::MARKER);
        $second = $this->placeDestination($other);

        $named = array_map(fn (PluginState $state): InstalledPlugin|Refusal => $this->changeState($this->destination, $state), [PluginState::Closing, PluginState::HistoryOnly, PluginState::Off]);
        $this->settings->set(BackupSettings::DESTINATION, $second);
        $elsewhere = $this->changeState($this->destination, PluginState::Off);
        $this->settings->set(BackupSettings::DESTINATION, '');
        $theOneLeft = $this->changeState($second, PluginState::Off);

        foreach ($named as $refused) {
            $this->assertInstanceOf(Refusal::class, $refused);
            $this->assertSame(RefusalCode::StillDependedOn, $refused->code);
            $this->assertStringContainsString('Backups go to it', $refused->message);
            $this->assertStringContainsString(BackupSettings::DESTINATION, $refused->message);
        }
        $this->assertInstanceOf(InstalledPlugin::class, $elsewhere);
        $this->assertSame(PluginState::Off, $elsewhere->state);
        $this->assertInstanceOf(Refusal::class, $theOneLeft, 'With no destination named, the one in use is where backups go.');
        $this->assertSame(RefusalCode::StillDependedOn, $theOneLeft->code);
    }

    public function test_the_one_destination_an_update_changed_is_neither_wound_down_nor_switched_off_while_no_destination_is_named(): void
    {
        $this->settings->set(BackupSettings::DESTINATION, '');
        $manifest = $this->pluginRoot.'/'.$this->destination.'/manifest.json';
        file_put_contents($manifest, str_replace('"version":"', '"version":"9.', (string) file_get_contents($manifest)));
        $this->app->instance(PluginFolders::class, new PluginFolders([$this->pluginRoot], $this->log));
        $this->app->forgetInstance(PluginRegistry::class);
        $this->app->forgetInstance(BackupDestinations::class);

        $refused = array_map(fn (PluginState $state): InstalledPlugin|Refusal => $this->changeState($this->destination, $state), [PluginState::Closing, PluginState::HistoryOnly, PluginState::Off]);

        foreach ($refused as $refusal) {
            $this->assertInstanceOf(Refusal::class, $refusal, 'The update pauses nothing, so backups still go to it.');
            $this->assertSame(RefusalCode::StillDependedOn, $refusal->code);
            $this->assertStringContainsString(BackupSettings::DESTINATION, $refusal->message);
        }
    }

    public function test_the_setting_takes_only_a_destination_in_use(): void
    {
        $checks = $this->app->make(SettingChecks::class);
        $folders = [];
        foreach ([PluginState::Closing, PluginState::Off] as $state) {
            $folder = $this->newFolder('other');
            touch($folder.'/'.FolderBackupDestination::MARKER);
            $name = $this->placeDestination($folder);
            $this->settings->set(BackupSettings::DESTINATION, $this->destination);
            $this->assertInstanceOf(InstalledPlugin::class, $this->changeState($name, $state));
            $folders[$state->value] = $name;
        }

        $this->assertNull($checks->problem(BackupSettings::DESTINATION, ''));
        $this->assertNull($checks->problem(BackupSettings::DESTINATION, $this->destination));
        $this->assertStringContainsString('is in use', (string) $checks->problem(BackupSettings::DESTINATION, $folders['closing']));
        $this->assertNotNull($checks->problem(BackupSettings::DESTINATION, $folders['off']));
        $this->assertNotNull($checks->problem(BackupSettings::DESTINATION, 'NoSuchDestination'));
    }

    /**
     * Give a plugin a state as an admin would.
     *
     * @param  string  $name  The plugin's name.
     * @param  PluginState  $state  The state.
     */
    private function changeState(string $name, PluginState $state): InstalledPlugin|Refusal
    {
        $plugin = null;
        foreach ($this->app->make(PluginRegistry::class)->installed() as $installed) {
            if ($installed->name() === $name) {
                $plugin = $installed;
            }
        }
        $this->assertNotNull($plugin);
        $administration = $this->app->make(PluginAdministration::class);

        return $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), static fn (): InstalledPlugin|Refusal => DB::transaction(static fn (): InstalledPlugin|Refusal => $administration->changeState($plugin, $state)));
    }
}
