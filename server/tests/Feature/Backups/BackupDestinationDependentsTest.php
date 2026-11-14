<?php

declare(strict_types=1);

namespace Tests\Feature\Backups;

use App\Contracts\ActorContext;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\ProviderState;
use App\Services\Integrations\ProviderAdministration;
use App\Services\Integrations\ProviderRegistry;
use App\Support\Backups\BackupSettings;
use App\Support\Integrations\InstalledProvider;
use App\Support\Refusal;
use App\Support\Settings\SettingChecks;
use Illuminate\Support\Facades\DB;
use Providers\FolderBackup\FolderBackupDestination;
use Tests\Support\FakeActorContext;

/**
 * The destination backups go to still depends on being there (docs/design.md INT-15, OPS-34): it is
 * neither wound down nor switched off while the setting names it, or names none and it is the one
 * destination in use; and the setting names only a destination in use.
 */
final class BackupDestinationDependentsTest extends BackupsTestCase
{
    public function test_the_destination_backups_go_to_is_neither_wound_down_nor_switched_off_until_they_go_elsewhere(): void
    {
        $other = $this->newFolder('other');
        touch($other.'/'.FolderBackupDestination::MARKER);
        $second = $this->placeDestination($other);

        $named = array_map(fn (ProviderState $state): InstalledProvider|Refusal => $this->changeState($this->destination, $state), [ProviderState::Closing, ProviderState::HistoryOnly, ProviderState::Off]);
        $this->settings->set(BackupSettings::DESTINATION, $second);
        $elsewhere = $this->changeState($this->destination, ProviderState::Off);
        $this->settings->set(BackupSettings::DESTINATION, '');
        $theOneLeft = $this->changeState($second, ProviderState::Off);

        foreach ($named as $refused) {
            $this->assertInstanceOf(Refusal::class, $refused);
            $this->assertSame(RefusalCode::StillDependedOn, $refused->code);
            $this->assertStringContainsString('Backups go to it', $refused->message);
            $this->assertStringContainsString(BackupSettings::DESTINATION, $refused->message);
        }
        $this->assertInstanceOf(InstalledProvider::class, $elsewhere);
        $this->assertSame(ProviderState::Off, $elsewhere->state);
        $this->assertInstanceOf(Refusal::class, $theOneLeft, 'With no destination named, the one in use is where backups go.');
        $this->assertSame(RefusalCode::StillDependedOn, $theOneLeft->code);
    }

    public function test_the_setting_takes_only_a_destination_in_use(): void
    {
        $checks = $this->app->make(SettingChecks::class);
        $folders = [];
        foreach ([ProviderState::Closing, ProviderState::Off] as $state) {
            $folder = $this->newFolder('other');
            touch($folder.'/'.FolderBackupDestination::MARKER);
            $name = $this->placeDestination($folder);
            $this->settings->set(BackupSettings::DESTINATION, $this->destination);
            $this->assertInstanceOf(InstalledProvider::class, $this->changeState($name, $state));
            $folders[$state->value] = $name;
        }

        $this->assertNull($checks->problem(BackupSettings::DESTINATION, ''));
        $this->assertNull($checks->problem(BackupSettings::DESTINATION, $this->destination));
        $this->assertStringContainsString('is in use', (string) $checks->problem(BackupSettings::DESTINATION, $folders['closing']));
        $this->assertNotNull($checks->problem(BackupSettings::DESTINATION, $folders['off']));
        $this->assertNotNull($checks->problem(BackupSettings::DESTINATION, 'NoSuchDestination'));
    }

    /**
     * Give a provider a state as an admin would.
     *
     * @param  string  $name  The provider's name.
     * @param  ProviderState  $state  The state.
     */
    private function changeState(string $name, ProviderState $state): InstalledProvider|Refusal
    {
        $provider = null;
        foreach ($this->app->make(ProviderRegistry::class)->installed() as $installed) {
            if ($installed->name() === $name) {
                $provider = $installed;
            }
        }
        $this->assertNotNull($provider);
        $administration = $this->app->make(ProviderAdministration::class);

        return $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), static fn (): InstalledProvider|Refusal => DB::transaction(static fn (): InstalledProvider|Refusal => $administration->changeState($provider, $state)));
    }
}
