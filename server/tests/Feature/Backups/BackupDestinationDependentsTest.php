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
use Illuminate\Support\Facades\DB;
use Providers\FolderBackup\FolderBackupDestination;
use Tests\Support\FakeActorContext;

/**
 * The destination backups go to still depends on being there (docs/design.md INT-15, OPS-34): it is
 * not switched off while the setting names it, or names none and it is the one destination in use.
 */
final class BackupDestinationDependentsTest extends BackupsTestCase
{
    public function test_the_destination_backups_go_to_is_not_switched_off_until_they_go_elsewhere(): void
    {
        $other = $this->newFolder('other');
        touch($other.'/'.FolderBackupDestination::MARKER);
        $second = $this->placeDestination($other);

        $named = $this->switchOff($this->destination);
        $this->settings->set(BackupSettings::DESTINATION, $second);
        $elsewhere = $this->switchOff($this->destination);
        $this->settings->set(BackupSettings::DESTINATION, '');
        $theOneLeft = $this->switchOff($second);

        $this->assertInstanceOf(Refusal::class, $named);
        $this->assertSame(RefusalCode::StillDependedOn, $named->code);
        $this->assertStringContainsString('Backups go to it', $named->message);
        $this->assertInstanceOf(InstalledProvider::class, $elsewhere);
        $this->assertSame(ProviderState::Off, $elsewhere->state);
        $this->assertInstanceOf(Refusal::class, $theOneLeft, 'With no destination named, the one in use is where backups go.');
        $this->assertSame(RefusalCode::StillDependedOn, $theOneLeft->code);
    }

    /**
     * Switch a provider off as an admin would.
     *
     * @param  string  $name  The provider's name.
     */
    private function switchOff(string $name): InstalledProvider|Refusal
    {
        $provider = null;
        foreach ($this->app->make(ProviderRegistry::class)->installed() as $installed) {
            if ($installed->name() === $name) {
                $provider = $installed;
            }
        }
        $this->assertNotNull($provider);
        $administration = $this->app->make(ProviderAdministration::class);

        return $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), static fn (): InstalledProvider|Refusal => DB::transaction(static fn (): InstalledProvider|Refusal => $administration->changeState($provider, ProviderState::Off)));
    }
}
