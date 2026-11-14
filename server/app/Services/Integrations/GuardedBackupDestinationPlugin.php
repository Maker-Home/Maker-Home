<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Contracts\Capabilities\BackupDestinationInterface;
use App\Contracts\Capabilities\BackupObject;
use App\Contracts\Capabilities\SelfTestOutcome;
use App\Contracts\Capabilities\StoredBackup;
use App\Enums\Integrations\BackupDestinationAbility;
use App\Support\Backups\BackupSettings;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;

/**
 * A backup destination as the core is handed it (docs/design.md INT-11): every call goes through the
 * guard, and an optional call the plugin does not declare is never made. Storing a backup and giving
 * one back move a whole backup, so they are held to the backups' own limit, `backupTransferSeconds`, and
 * not to the limit of an ordinary call (OPS-34, R83).
 */
final readonly class GuardedBackupDestinationPlugin implements BackupDestinationInterface
{
    /**
     * @param  PluginGuard  $guard  The boundary.
     * @param  InstalledPlugin  $plugin  Which plugin it is.
     * @param  BackupDestinationInterface  $inner  The plugin itself.
     */
    public function __construct(
        private PluginGuard $guard,
        private InstalledPlugin $plugin,
        private BackupDestinationInterface $inner,
    ) {}

    /**
     * The plugin's own test, guarded.
     */
    #[\Override]
    public function selfTest(): SelfTestOutcome|Refusal
    {
        return $this->guard->call($this->plugin, 'backupDestinationInterface.selfTest', fn (): SelfTestOutcome|Refusal => $this->inner->selfTest(), static fn (mixed $answer): bool => $answer instanceof SelfTestOutcome);
    }

    /**
     * Keep one backup, guarded.
     *
     * @param  BackupObject  $backup  The backup.
     */
    #[\Override]
    public function store(BackupObject $backup): StoredBackup|Refusal
    {
        return $this->guard->refuseActing($this->plugin, 'backupDestinationInterface.store') ?? $this->guard->call($this->plugin, 'backupDestinationInterface.store', fn (): StoredBackup|Refusal => $this->inner->store($backup), static fn (mixed $answer): bool => $answer instanceof StoredBackup, BackupSettings::TRANSFER_SECONDS);
    }

    /**
     * Copy a backup back, guarded.
     *
     * @param  StoredBackup  $backup  The backup.
     * @param  string  $toPath  The local file to write.
     *
     * @throws \LogicException When the plugin does not declare that it gives back.
     */
    #[\Override]
    public function giveBack(StoredBackup $backup, string $toPath): true|Refusal
    {
        $this->demand(BackupDestinationAbility::GivesBack);

        return $this->guard->call($this->plugin, 'backupDestinationInterface.giveBack', fn (): true|Refusal => $this->inner->giveBack($backup, $toPath), static fn (mixed $answer): bool => $answer === true, BackupSettings::TRANSFER_SECONDS);
    }

    /**
     * The backups it holds, guarded.
     *
     * @return list<StoredBackup>|Refusal
     *
     * @throws \LogicException When the plugin does not declare that it lists.
     */
    #[\Override]
    public function stored(): array|Refusal
    {
        $this->demand(BackupDestinationAbility::Lists);

        return $this->guard->call(
            $this->plugin,
            'backupDestinationInterface.stored',
            fn (): array|Refusal => $this->inner->stored(),
            static fn (mixed $answer): bool => is_array($answer) && array_is_list($answer) && array_filter($answer, static fn (mixed $item): bool => ! $item instanceof StoredBackup) === [],
        );
    }

    /**
     * Remove a backup, guarded.
     *
     * @param  StoredBackup  $backup  The backup.
     *
     * @throws \LogicException When the plugin does not declare that it removes.
     */
    #[\Override]
    public function remove(StoredBackup $backup): true|Refusal
    {
        $this->demand(BackupDestinationAbility::Removes);

        return $this->guard->refuseActing($this->plugin, 'backupDestinationInterface.remove') ?? $this->guard->call($this->plugin, 'backupDestinationInterface.remove', fn (): true|Refusal => $this->inner->remove($backup), static fn (mixed $answer): bool => $answer === true);
    }

    /**
     * Stop a call to an ability the plugin does not declare: the core asks before it relies on one.
     *
     * @param  BackupDestinationAbility  $ability  The ability.
     *
     * @throws \LogicException When it is not declared.
     */
    private function demand(BackupDestinationAbility $ability): void
    {
        if (! $this->plugin->can($ability)) {
            throw new \LogicException("The plugin {$this->plugin->name()} does not declare {$ability->value}; ask before relying on it.");
        }
    }
}
