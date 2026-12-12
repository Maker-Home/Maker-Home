<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

/**
 * An object a storage plugin keeps (docs/design.md section 6.2): its path in the plugin's own terms, and
 * the size and SHA-256 of what it keeps. The core records all three, and gives them back to read, test or
 * delete the object.
 */
final readonly class StoredObject
{
    /**
     * @param  string  $path  Where the plugin keeps it.
     * @param  int  $sizeBytes  Its size as kept.
     * @param  string  $sha256  The SHA-256 of what is kept, in hex.
     *
     * @throws PluginNonsense When the path, the size or the checksum is not well formed.
     */
    public function __construct(
        public string $path,
        public int $sizeBytes,
        public string $sha256,
    ) {
        if (trim($path) === '' || str_contains($path, "\0") || $sizeBytes < 0 || preg_match('/^[0-9a-f]{64}\z/', $sha256) !== 1) {
            throw new PluginNonsense('A kept object has its path, its size and its SHA-256 in hex.');
        }
    }
}
