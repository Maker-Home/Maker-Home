<?php

/*
 * The backups' own wiring, from the environment (OPS-3, OPS-30, SEC-4, SEC-64).
 *
 * MH_BACKUP_KEY is the key every backup is made with, in the master key's form (<version>:<hex>, as
 * mh config generate-key prints), and is not the master key: a backup alone is not the whole system.
 * MH_BACKUP_KEY_PREVIOUS holds the retired backup keys, comma-separated in the same form, and is read
 * with only: a backup names the version of the key it was made with and is read with the key of that
 * version. Both are read here and nowhere else. Outside development the server does not start without
 * MH_BACKUP_KEY, on the development key, on a backup key that is a master key, or with a retired key of
 * the current key's version (App\Support\Backups\BackupKeyRules).
 *
 * Replacing the backup key, beside the master key's replacement (production/README.md, Keys):
 * make a new key with mh config generate-key and give it the next version; move the old one into
 * MH_BACKUP_KEY_PREVIOUS and put the new one in MH_BACKUP_KEY; make every server service again, since a
 * restart does not reread the environment file; keep a sealed
 * copy of the new key where the old one is kept (OPS-30). New backups are made with the new key from then
 * on, and every kept backup is still read. Once no kept backup was made with the old key (once the
 * destination's retention has let every backup made with the old key go, or when it lists none), take it out of
 * MH_BACKUP_KEY_PREVIOUS. The PostgreSQL tools (pg_dump and pg_restore) are looked for in the folders of
 * the process's PATH, and then in PostgreSQL's own folders on a Debian or Ubuntu host, the newest version
 * first.
 */

declare(strict_types=1);

$backupKey = env('MH_BACKUP_KEY');
$previousBackupKeys = env('MH_BACKUP_KEY_PREVIOUS');
$searchPath = env('PATH');

return [
    'key' => is_string($backupKey) ? $backupKey : null,
    'previous_keys' => is_string($previousBackupKeys) ? $previousBackupKeys : null,
    'tool_folders' => array_values(array_filter([
        ...explode(':', is_string($searchPath) ? $searchPath : ''),
        ...array_reverse(glob('/usr/lib/postgresql/*/bin') ?: []),
    ], static fn (string $folder): bool => $folder !== '')),
];
