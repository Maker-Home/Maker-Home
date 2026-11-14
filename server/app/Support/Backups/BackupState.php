<?php

declare(strict_types=1);

namespace App\Support\Backups;

/**
 * The state of the backups (docs/design.md OPS-36): the last good backup of the database, the last
 * backup that holds every stored file whole, the last restore test, and whether the backup is stale. Derived from `backup_runs` each time it is asked, never
 * stored.
 */
final readonly class BackupState
{
    /**
     * @param  ?BackupRunRecord  $lastGoodBackup  The newest backup of the database that succeeded.
     * @param  ?BackupRunRecord  $lastRestoreTest  The newest restore test, however it ended.
     * @param  ?BackupRunRecord  $lastWholeStoredFiles  The newest backup of the stored files that holds every
     *                                                  file its database recorded whole.
     * @param  bool  $stale  Whether there is no good backup, or the last one is older than the setting allows.
     * @param  int  $staleAfterHours  The setting.
     */
    public function __construct(
        public ?BackupRunRecord $lastGoodBackup,
        public ?BackupRunRecord $lastRestoreTest,
        public bool $stale,
        public int $staleAfterHours,
        public ?BackupRunRecord $lastWholeStoredFiles = null,
    ) {}
}
