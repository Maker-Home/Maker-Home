<?php

/*
 * The backups' own wiring, from the environment (docs/design.md OPS-3, OPS-30, SEC-4).
 *
 * MH_BACKUP_KEY is the key every backup is encrypted with, in the master key's form (<version>:<hex>,
 * as mh config generate-key prints), and is not the master key: a backup alone is not the whole system.
 * It is read here and nowhere else. A process without it starts, and every backup and restore test it is
 * asked for fails and says why (App\Services\Backups\BackupKeySource).
 *
 * The PostgreSQL tools (pg_dump and pg_restore) are looked for in the folders of the process's PATH, and
 * then in PostgreSQL's own folders on a Debian or Ubuntu host, the newest version first.
 */

declare(strict_types=1);

$backupKey = env('MH_BACKUP_KEY');
$searchPath = env('PATH');

return [
    'key' => is_string($backupKey) ? $backupKey : null,
    'tool_folders' => array_values(array_filter([
        ...explode(':', is_string($searchPath) ? $searchPath : ''),
        ...array_reverse(glob('/usr/lib/postgresql/*/bin') ?: []),
    ], static fn (string $folder): bool => $folder !== '')),
];
