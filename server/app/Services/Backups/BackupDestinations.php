<?php

declare(strict_types=1);

namespace App\Services\Backups;

use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\BackupDestinationAbility;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\PluginWork;
use App\Services\Integrations\PluginRegistry;
use App\Support\Backups\BackupSettings;
use App\Support\Backups\ChosenDestination;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;

/**
 * Which destination the backups go to (docs/design.md OPS-34): the backup destination plugin the
 * setting names, handed out by the plugin registry, guarded. With the setting empty it is the one
 * destination that is not off, when there is exactly one; with none, or several and none named, no
 * backup is made, and the refusal says which to set.
 */
final readonly class BackupDestinations
{
    /**
     * @param  PluginRegistry  $registry  The plugins.
     * @param  SettingsReader  $settings  The destination's name.
     */
    public function __construct(
        private PluginRegistry $registry,
        private SettingsReader $settings,
    ) {}

    /**
     * Whether backups go to a plugin: the setting names it, or names none and it is in a state that takes
     * on new work while no other destination is handed out. While they do, it is neither wound down nor
     * switched off (INT-15). The plugin's state is asked, not whether it is handed out now: one whose
     * update waits is handed nothing until a change of state accepts the folder, and winding it down is
     * such a change. The setting is read as stored, under the lock of the plugins' states.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     */
    public function dependsOn(InstalledPlugin $plugin): bool
    {
        if ($plugin->manifest->capability !== Capability::BackupDestinationInterface) {
            return false;
        }
        $named = trim($this->settings->storedText(BackupSettings::DESTINATION));
        if ($named !== '') {
            return $named === $plugin->name();
        }
        if (! PluginWork::New->allowedIn($plugin->state)) {
            return false;
        }
        foreach ($this->registry->ofCapability(Capability::BackupDestinationInterface) as $other) {
            if ($other->name() !== $plugin->name()) {
                return false;
            }
        }

        return true;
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
        foreach ($this->registry->ofCapability(Capability::BackupDestinationInterface) as $plugin) {
            if ($plugin->name() === $named) {
                return null;
            }
        }

        return "No backup destination named {$named} is in use, so no backup would be created; put it in use first, then name it.";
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
        $handed = $this->registry->ofCapability(Capability::BackupDestinationInterface);
        $chosen = null;
        if ($named === '') {
            if (count($handed) !== 1) {
                return new Refusal(
                    RefusalCode::Unavailable,
                    $handed === [] ? 'No backup destination is in use, so no backup can be created.' : 'More than one backup destination is in use, and the setting '.BackupSettings::DESTINATION.' names none of them.',
                    'A backup goes to the backup destination plugin the setting names; turn one on, or name one.',
                );
            }
            $chosen = $handed[0];
        } else {
            foreach ($handed as $plugin) {
                if ($plugin->name() === $named) {
                    $chosen = $plugin;
                }
            }
            if ($chosen === null) {
                return new Refusal(RefusalCode::Unavailable, "The backup destination {$named} is not installed or is off, so no backup can be created.", 'The setting '.BackupSettings::DESTINATION.' names a plugin that is not handed out.');
            }
        }
        $destination = $this->registry->backupDestination($chosen);
        if ($destination instanceof Refusal) {
            return $destination;
        }

        return new ChosenDestination($chosen->name(), $destination, $chosen->can(BackupDestinationAbility::GivesBack), $chosen->can(BackupDestinationAbility::Lists), $chosen->can(BackupDestinationAbility::Removes));
    }
}
