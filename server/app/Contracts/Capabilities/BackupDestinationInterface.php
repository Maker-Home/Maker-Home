<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Enums\Integrations\BackupDestinationAbility;
use App\Support\Refusal;

/**
 * The `backupDestinationInterface` capability (docs/design.md section 6.2, OPS-34, D156, D180): where a backup,
 * or the copy of the audit trail, is sent, already encrypted. Whether it gives a backup back, lists what
 * it holds and removes one are its declared abilities ({@see BackupDestinationAbility}). Which backups are
 * kept, and when one is stale, is the core's to decide.
 */
interface BackupDestinationInterface extends PluginInterface
{
    /** The contract's version (INT-12). */
    public const string VERSION = '1';

    /**
     * Keep one backup. Storing one under a name it already holds with the same checksum stores nothing
     * again and answers as the first did.
     *
     * @param  BackupObject  $backup  The encrypted backup, as a local file.
     * @return StoredBackup|Refusal A refusal with code `unavailable` when it cannot take it now.
     */
    public function store(BackupObject $backup): StoredBackup|Refusal;

    /**
     * Copy a backup it holds back to a local file, for a restore test. Only a destination that declares
     * it gives back is asked.
     *
     * @param  StoredBackup  $backup  The backup, as {@see store()} answered it.
     * @param  string  $toPath  The local file to write.
     * @return true|Refusal A refusal with code `notFound` when it no longer holds it.
     */
    public function giveBack(StoredBackup $backup, string $toPath): true|Refusal;

    /**
     * The backups it holds, the newest first. Only a destination that declares it lists is asked.
     *
     * @return list<StoredBackup>|Refusal
     */
    public function stored(): array|Refusal;

    /**
     * Remove a backup it holds. Only a destination that declares it removes is asked.
     *
     * @param  StoredBackup  $backup  The backup.
     * @return true|Refusal A refusal with code `notFound` when it no longer holds it.
     */
    public function remove(StoredBackup $backup): true|Refusal;
}
