<?php

declare(strict_types=1);

namespace App\Services\Backups;

use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\BackupDestinationAbility;
use App\Enums\Integrations\Capability;
use App\Services\Integrations\ProviderRegistry;
use App\Support\Backups\BackupSettings;
use App\Support\Backups\ChosenDestination;
use App\Support\Integrations\InstalledProvider;
use App\Support\Refusal;

/**
 * Which destination the backups go to (docs/design.md OPS-34): the backup destination provider the
 * setting names, handed out by the provider registry, guarded. With the setting empty it is the one
 * destination that is not off, when there is exactly one; with none, or several and none named, no
 * backup is made, and the refusal says which to set.
 */
final readonly class BackupDestinations
{
    /**
     * @param  ProviderRegistry  $registry  The providers.
     * @param  SettingsReader  $settings  The destination's name.
     */
    public function __construct(
        private ProviderRegistry $registry,
        private SettingsReader $settings,
    ) {}

    /**
     * Whether backups go to a provider: the setting names it, or names none and it is the one destination
     * handed out. While they do, it is not switched off (INT-15).
     *
     * @param  InstalledProvider  $provider  The provider.
     */
    public function dependsOn(InstalledProvider $provider): bool
    {
        if ($provider->manifest->capability !== Capability::BackupDestination) {
            return false;
        }
        $named = trim($this->settings->text(BackupSettings::DESTINATION));
        if ($named !== '') {
            return $named === $provider->name();
        }
        $handed = $this->registry->ofCapability(Capability::BackupDestination);

        return count($handed) === 1 && $handed[0]->name() === $provider->name();
    }

    /**
     * What is wrong with a value of the setting that names the destination (OPS-34, INT-15): it is empty,
     * or the name of a backup destination the registry hands new work, in use and fitting. One that is
     * off, wound down or does not fit takes no backup, so naming it would stop every backup.
     *
     * @param  string  $value  The setting's value.
     * @return ?string Null when the value may be stored, or is stored and backups still go.
     */
    public function settingProblem(string $value): ?string
    {
        $named = trim($value);
        if ($named === '') {
            return null;
        }
        foreach ($this->registry->ofCapability(Capability::BackupDestination) as $provider) {
            if ($provider->name() === $named) {
                return null;
            }
        }

        return "No backup destination named {$named} is in use, so no backup would be made; put it in use first, then name it.";
    }

    /**
     * The destination backups go to now.
     *
     * @return ChosenDestination|Refusal A refusal with code `unavailable` when none is set, the one named is
     *                                   not installed or is off, or it cannot be made.
     */
    public function current(): ChosenDestination|Refusal
    {
        $named = trim($this->settings->text(BackupSettings::DESTINATION));
        $handed = $this->registry->ofCapability(Capability::BackupDestination);
        $chosen = null;
        if ($named === '') {
            if (count($handed) !== 1) {
                return new Refusal(
                    RefusalCode::Unavailable,
                    $handed === [] ? 'No backup destination is in use, so no backup can be made.' : 'More than one backup destination is in use, and the setting '.BackupSettings::DESTINATION.' names none of them.',
                    'A backup goes to the backup destination provider the setting names; turn one on, or name one.',
                );
            }
            $chosen = $handed[0];
        } else {
            foreach ($handed as $provider) {
                if ($provider->name() === $named) {
                    $chosen = $provider;
                }
            }
            if ($chosen === null) {
                return new Refusal(RefusalCode::Unavailable, "The backup destination {$named} is not installed or is off, so no backup can be made.", 'The setting '.BackupSettings::DESTINATION.' names a provider that is not handed out.');
            }
        }
        $destination = $this->registry->backupDestination($chosen);
        if ($destination instanceof Refusal) {
            return $destination;
        }

        return new ChosenDestination($chosen->name(), $destination, $chosen->can(BackupDestinationAbility::GivesBack), $chosen->can(BackupDestinationAbility::Lists), $chosen->can(BackupDestinationAbility::Removes));
    }
}
