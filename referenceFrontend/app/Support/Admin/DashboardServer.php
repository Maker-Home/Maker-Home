<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\ApiClient\BackupStatus;
use App\ApiClient\Health;
use App\Support\Api\ShownRefusal;

/**
 * The admin home's card for the server and its backups (docs/design.md OPS-4, OPS-36): whether the
 * server answers as healthy (readHealth) and the state of the backups (readBackupStatus), each as the
 * API answered it or with its refusal in the API's words. Whether a backup is stale is the API's answer,
 * never worked out here.
 */
final readonly class DashboardServer
{
    /**
     * @param  ?Health  $health  The server's health; null where the API refused it.
     * @param  ?ShownRefusal  $healthRefusal  The refusal of the health; null where it answered.
     * @param  ?BackupStatus  $backups  The state of the backups; null where the API refused it.
     * @param  ?ShownRefusal  $backupsRefusal  The refusal of the backups; null where it answered.
     */
    public function __construct(
        public ?Health $health,
        public ?ShownRefusal $healthRefusal,
        public ?BackupStatus $backups,
        public ?ShownRefusal $backupsRefusal,
    ) {}
}
