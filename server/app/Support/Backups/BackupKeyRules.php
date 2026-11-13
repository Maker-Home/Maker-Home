<?php

declare(strict_types=1);

namespace App\Support\Backups;

use App\Support\Secrets\MasterKey;

/**
 * What the server refuses to start with about the backups' keys (docs/design.md OPS-30, SEC-4, SEC-64),
 * so a backup is never made under a key that protects nothing.
 *
 * In every environment: `MH_BACKUP_KEY_PREVIOUS` must be keys in their form, none of the version of
 * `MH_BACKUP_KEY` and no version twice, and no backup key may be a master key, of any version the
 * process holds: a backup alone would then open every secret it holds. Outside development, also:
 * `MH_BACKUP_KEY` must be set, in its form, and must not be the development key that
 * `compose.override.yml` commits, which is recognized by its fingerprint.
 */
final readonly class BackupKeyRules
{
    /** The SHA-256 of the development backup key that compose.override.yml commits, refused anywhere else. */
    public const string DEVELOPMENT_KEY_FINGERPRINT = '8ffce079af3c525e1f2402a9d16bbc7b8efbba430b11068915ce4fe79e74331e';

    /**
     * What is wrong with the keys a process was given; null when it may start.
     *
     * @param  bool  $development  Whether the process runs on a developer's machine or in a test run.
     * @param  ?string  $backupKey  `MH_BACKUP_KEY`.
     * @param  ?string  $previousBackupKeys  `MH_BACKUP_KEY_PREVIOUS`.
     * @param  ?string  $masterKey  `MH_ENCRYPTION_KEY`.
     * @param  ?string  $previousMasterKeys  `MH_ENCRYPTION_KEY_PREVIOUS`.
     * @return ?string The reason, which never repeats a key.
     */
    public static function problemAtStart(
        bool $development,
        #[\SensitiveParameter] ?string $backupKey,
        #[\SensitiveParameter] ?string $previousBackupKeys,
        #[\SensitiveParameter] ?string $masterKey,
        #[\SensitiveParameter] ?string $previousMasterKeys,
    ): ?string {
        $set = $backupKey !== null && trim($backupKey) !== '';
        if (! $set && ! $development) {
            return 'MH_BACKUP_KEY is not set: outside development the server starts only with the backups\' own key (mh config generate-key makes one), and never makes a backup without it.';
        }
        if ($set && ! $development && hash_equals(self::DEVELOPMENT_KEY_FINGERPRINT, hash('sha256', $backupKey))) {
            return 'MH_BACKUP_KEY is the development key, which the repository holds; outside development the server starts only with a backup key of its own (mh config generate-key).';
        }
        try {
            $keys = $set ? [BackupKey::fromText($backupKey)] : [];
            $previous = BackupKey::listFromText($previousBackupKeys);
            if ($keys !== []) {
                new BackupKeys($keys[0], $previous);
            }
        } catch (\InvalidArgumentException $wrong) {
            return $wrong->getMessage();
        }
        try {
            $masters = [...($masterKey === null || trim($masterKey) === '' ? [] : [MasterKey::fromText($masterKey)]), ...MasterKey::listFromText($previousMasterKeys)];
        } catch (\InvalidArgumentException) {
            return null;
        }
        foreach ([...$keys, ...$previous] as $key) {
            foreach ($masters as $master) {
                if ($key->sameBytesAs($master)) {
                    return "A backup key (version {$key->version}) is the master key (version {$master->version}): the backups have a key of their own, so a backup alone is not the whole system.";
                }
            }
        }

        return null;
    }
}
