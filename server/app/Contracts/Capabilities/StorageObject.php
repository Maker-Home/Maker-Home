<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

/**
 * One object to keep at a storage provider (docs/design.md section 6.2, SEC-17): its name, the stream of
 * its bytes, already in the form the core keeps them in, and their size and SHA-256, so the provider can
 * prove it kept them whole.
 */
final readonly class StorageObject
{
    /** The longest name, in bytes. */
    public const int NAME_LIMIT = 255;

    /**
     * @param  string  $name  The name the core chose: segments of letters, digits, dots, dashes and
     *                        underscores, joined by slashes. A provider still refuses one that would reach
     *                        outside its store, whatever the core sends.
     * @param  \SplFileObject  $content  The bytes, read from the start.
     * @param  int  $sizeBytes  How many bytes the stream holds.
     * @param  string  $sha256  The SHA-256 of the bytes, in hex.
     *
     * @throws \InvalidArgumentException When the name is empty or too long, or the size or the checksum is
     *                                   not well formed.
     */
    public function __construct(
        public string $name,
        public \SplFileObject $content,
        public int $sizeBytes,
        public string $sha256,
    ) {
        if ($name === '' || strlen($name) > self::NAME_LIMIT || str_contains($name, "\0") || $sizeBytes < 0 || preg_match('/^[0-9a-f]{64}\z/', $sha256) !== 1) {
            throw new \InvalidArgumentException('An object to keep has a name, its size and its SHA-256 in hex.');
        }
    }
}
