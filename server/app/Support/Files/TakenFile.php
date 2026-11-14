<?php

declare(strict_types=1);

namespace App\Support\Files;

use App\Enums\Files\StoredFileType;

/**
 * A file taken in and found fit for its purpose, written to a local file in the form it is kept in
 * (docs/design.md SEC-17): its type, decided from its bytes, its own size and SHA-256, and the size and
 * SHA-256 of what was written, which differ where it is kept encrypted.
 */
final readonly class TakenFile
{
    /**
     * @param  StoredFileType  $type  Its type.
     * @param  int  $sizeBytes  Its own size.
     * @param  string  $sha256  The SHA-256 of its own bytes, in hex: its fingerprint.
     * @param  int  $keptSizeBytes  The size of what was written.
     * @param  string  $keptSha256  The SHA-256 of what was written, in hex.
     */
    public function __construct(
        public StoredFileType $type,
        public int $sizeBytes,
        public string $sha256,
        public int $keptSizeBytes,
        public string $keptSha256,
    ) {}
}
