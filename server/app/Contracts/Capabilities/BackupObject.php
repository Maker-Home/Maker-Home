<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Enums\Integrations\BackupType;

/**
 * One encrypted backup, ready to send (OPS-3, OPS-34).
 */
final readonly class BackupObject
{
    /**
     * @param  string  $name  Its name: letters, digits, dots, dashes and underscores.
     * @param  BackupType  $type  What it holds.
     * @param  string  $localPath  The local file that holds it, encrypted.
     * @param  int  $sizeBytes  Its size.
     * @param  string  $sha256  The SHA-256 of the file, in hex.
     * @param  bool  $whole  Whether it holds all it is meant to: always for the database and the audit trail; for
     *                       the stored files, whether every file was read whole into it.
     *
     * @throws \InvalidArgumentException When the name, the size or the checksum is not well formed.
     */
    public function __construct(
        public string $name,
        public BackupType $type,
        public string $localPath,
        public int $sizeBytes,
        public string $sha256,
        public bool $whole = true,
    ) {
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,199}$/', $name) !== 1 || $sizeBytes < 0 || preg_match('/^[0-9a-f]{64}$/', $sha256) !== 1) {
            throw new \InvalidArgumentException('A backup has a plain name, a size and a SHA-256 in hex.');
        }
    }
}
