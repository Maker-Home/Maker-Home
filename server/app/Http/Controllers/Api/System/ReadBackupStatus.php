<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\System;

use App\Http\Resources\Backups\BackupStatus as BackupStatusResource;
use App\Services\Backups\BackupStatus;

/**
 * Read the state of the backups (docs/design.md OPS-36). It answers the last good backup, when it was
 * made, its size and where it went; the last tested restore, when and how it ended; and whether the
 * backup is stale: there is no good backup, or the last one is older than the setting
 * `backupStaleAfterHours` allows.
 */
final readonly class ReadBackupStatus
{
    /**
     * @param  BackupStatus  $status  The state of the backups.
     */
    public function __construct(private BackupStatus $status) {}

    /**
     * The state now.
     */
    public function __invoke(): BackupStatusResource
    {
        return BackupStatusResource::of($this->status->now());
    }
}
