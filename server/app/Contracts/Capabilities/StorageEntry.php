<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

/**
 * An object a storage provider keeps (docs/design.md section 6.2): where it keeps it, in its own terms,
 * and the size and SHA-256 of what it keeps. The core records all three, and gives them back to open,
 * test or remove the object.
 */
final readonly class StorageEntry
{
    /**
     * @param  string  $location  Where the provider keeps it.
     * @param  int  $sizeBytes  Its size as kept.
     * @param  string  $sha256  The SHA-256 of what is kept, in hex.
     *
     * @throws ProviderNonsense When the location, the size or the checksum is not well formed.
     */
    public function __construct(
        public string $location,
        public int $sizeBytes,
        public string $sha256,
    ) {
        if (trim($location) === '' || str_contains($location, "\0") || $sizeBytes < 0 || preg_match('/^[0-9a-f]{64}\z/', $sha256) !== 1) {
            throw new ProviderNonsense('A kept object has its location, its size and its SHA-256 in hex.');
        }
    }
}
