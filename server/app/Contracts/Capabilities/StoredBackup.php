<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Enums\Integrations\BackupType;

/**
 * A backup a destination holds (OPS-34).
 */
final readonly class StoredBackup
{
    /**
     * @param  string  $name  Its name, as it was sent.
     * @param  BackupType  $type  What it holds.
     * @param  int  $sizeBytes  Its size as stored.
     * @param  string  $sha256  The SHA-256 of what is stored, in hex.
     * @param  \DateTimeImmutable  $storedAt  When it was stored.
     * @param  string  $location  Where the destination keeps it, in its own terms.
     * @param  bool  $whole  Whether it holds all it is meant to, as the backup it was written from said
     *                       ({@see BackupObject::$whole}).
     *
     * @throws PluginNonsense When the size, the checksum or the location is not well formed.
     */
    public function __construct(
        public string $name,
        public BackupType $type,
        public int $sizeBytes,
        public string $sha256,
        public \DateTimeImmutable $storedAt,
        public string $location,
        public bool $whole = true,
    ) {
        if ($sizeBytes < 0 || preg_match('/^[0-9a-f]{64}$/', $sha256) !== 1 || trim($location) === '') {
            throw new PluginNonsense('A stored backup has its size, its SHA-256 in hex and its location.');
        }
    }
}
