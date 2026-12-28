<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Enums\Integrations\BackupDestinationAbility;
use App\Support\Refusal;

/**
 * The `backupDestinationInterface` capability (INT-1, OPS-34, OPS-3): where a backup,
 * or the copy of the audit trail, is sent, already encrypted. Whether it downloads a backup, lists what it
 * holds and deletes one are its declared abilities ({@see BackupDestinationAbility}). Which backups are
 * kept is the destination's own rule, by its settings or by its storage's own lifecycle rules, and
 * {@see BackupRetention} offers it the rules of OPS-3; when one is stale is the core's to decide.
 */
interface BackupDestinationInterface extends PluginInterface
{
    /** The contract's version (INT-12). */
    public const string VERSION = '4';

    /**
     * Write one backup. Writing one under a name it already holds with the same checksum stores nothing
     * again and answers as the first did.
     *
     * @param  BackupObject  $backup  The encrypted backup, as a local file.
     * @return StoredBackup|Refusal A refusal with code `unavailable` when it cannot take it now.
     */
    public function write(BackupObject $backup): StoredBackup|Refusal;

    /**
     * Download a backup it holds to a local file, for a restore test. Only a destination that declares
     * it downloads is asked.
     *
     * @param  StoredBackup  $backup  The backup, as {@see write()} answered it.
     * @param  string  $toPath  The local file to write.
     * @return true|Refusal A refusal with code `notFound` when it does not hold it.
     */
    public function download(StoredBackup $backup, string $toPath): true|Refusal;

    /**
     * The backups it holds, the newest first. Only a destination that declares it lists is asked.
     *
     * @return list<StoredBackup>|Refusal
     */
    public function list(): array|Refusal;

    /**
     * Delete a backup it holds. Only a destination that declares it removes is asked.
     *
     * @return true|Refusal A refusal with code `notFound` when it does not hold it.
     */
    public function delete(StoredBackup $backup): true|Refusal;
}
