<?php

declare(strict_types=1);

namespace App\Enums\Backups;

/**
 * What a row of `backup_runs` records (docs/design.md OPS-3, OPS-35, R84).
 */
enum BackupRunKind: string
{
    /** A backup made and sent to the destination. */
    case Backup = 'backup';

    /** A backup taken back from the destination, restored into a scratch database and checked. */
    case RestoreTest = 'restoreTest';

    /** A backup taken back from the destination and restored into a named empty database, for good. */
    case Restore = 'restore';
}
