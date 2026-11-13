<?php

declare(strict_types=1);

namespace App\Enums\Backups;

/**
 * What a row of `backup_runs` records (docs/design.md OPS-3, OPS-35).
 */
enum BackupRunKind: string
{
    /** A backup made and sent to the destination. */
    case Backup = 'backup';

    /** A backup taken back from the destination, restored into a scratch database and checked. */
    case RestoreTest = 'restoreTest';
}
