<?php

declare(strict_types=1);

namespace App\Support\Backups;

/**
 * The backups' keys a process holds (docs/design.md OPS-30, SEC-64): the current one, which every new
 * backup is made with, and the retired ones from `MH_BACKUP_KEY_PREVIOUS`, which are only read with. A
 * backup names the version of the key it was made with, and is read with the key of that version.
 */
final readonly class BackupKeys
{
    /** @var array<int, BackupKey> Every key held, by version. */
    private array $byVersion;

    /**
     * @param  BackupKey  $current  The key new backups are made with.
     * @param  list<BackupKey>  $previous  The retired keys, read with only.
     *
     * @throws \InvalidArgumentException When two keys carry the same version, the current one included.
     */
    public function __construct(
        public BackupKey $current,
        array $previous = [],
    ) {
        $byVersion = [$current->version => $current];
        foreach ($previous as $retired) {
            if (isset($byVersion[$retired->version])) {
                throw new \InvalidArgumentException($retired->version === $current->version
                    ? "MH_BACKUP_KEY_PREVIOUS holds a key of version {$retired->version}, the version of MH_BACKUP_KEY: a replacement key takes a new version."
                    : "MH_BACKUP_KEY_PREVIOUS holds two keys of version {$retired->version}.");
            }
            $byVersion[$retired->version] = $retired;
        }
        $this->byVersion = $byVersion;
    }

    /**
     * The key of a version, when it is held.
     *
     * @param  int  $version  The version a backup names.
     */
    public function forVersion(int $version): ?BackupKey
    {
        return $this->byVersion[$version] ?? null;
    }

    /**
     * Every key held, the current one first.
     *
     * @return list<BackupKey>
     */
    public function all(): array
    {
        return array_values($this->byVersion);
    }

    /**
     * The versions only: the bytes stay out of every dump.
     *
     * @return array<string, list<int>>
     */
    public function __debugInfo(): array
    {
        return ['versions' => array_keys($this->byVersion)];
    }
}
