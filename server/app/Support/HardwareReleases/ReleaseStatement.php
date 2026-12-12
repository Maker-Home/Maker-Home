<?php

declare(strict_types=1);

namespace App\Support\HardwareReleases;

/**
 * The statement a piece of hardware checks before it runs a release (docs/design.md HW-15), written the one
 * way the reader writes it and reads it back, byte for byte. It is UTF-8 text, each line ended by one line
 * feed, in this order:
 *
 *     makerhome-reader release
 *     version 0.3.0
 *     size 11848235
 *     sha256 9f86d081884c7d659a2feaa0c55ad015a3bf4f1b2b0b822cd15d6c15b0f00a08
 *     backFrom 0.4.0
 *     signature 3q2+7w...
 *
 * The first line is the type's own ({@see ReleaseDetails}). The size is decimal with no leading zero, the
 * SHA-256 64 lower-case hexadecimal characters, and `backFrom` is there only for a release that goes back,
 * naming the one higher version it may replace, as the order wrote it. The signature is standard base64,
 * padded, of the 64-byte Ed25519 signature over every byte before its line, {@see body()}.
 *
 * It holds the reader's own refusals, so the server never signs what a reader would refuse to sign.
 */
final readonly class ReleaseStatement
{
    /** The largest program a statement names, in bytes, as the reader takes at most: 64 MiB. */
    public const int LARGEST_BYTES = 64 << 20;

    /** The length of an Ed25519 signature, in bytes. */
    public const int SIGNATURE_BYTES = 64;

    /**
     * @param  string  $firstLine  The type's first line, which names what the statement is about.
     * @param  string  $version  The release's version, numbered, as it was uploaded.
     * @param  int  $sizeBytes  The program's size in bytes, from 1 to {@see LARGEST_BYTES}.
     * @param  string  $sha256  The SHA-256 of the program's bytes, in lower-case hexadecimal.
     * @param  ?string  $backFrom  The one higher version this release may replace, as the order wrote it;
     *                             null for a release that only moves forward.
     *
     * @throws \InvalidArgumentException When any of them is one the reader would refuse to sign or to read.
     */
    public function __construct(
        public string $firstLine,
        public string $version,
        public int $sizeBytes,
        public string $sha256,
        public ?string $backFrom,
    ) {
        if ($firstLine === '' || preg_match('/[\x00-\x1F\x7F]/', $firstLine) === 1) {
            throw new \InvalidArgumentException('A statement\'s first line is one line of text.');
        }
        if (! ReleaseVersion::numbered($version)) {
            throw new \InvalidArgumentException('A statement names a numbered version.');
        }
        if ($backFrom !== null && (! ReleaseVersion::numbered($backFrom) || ReleaseVersion::compare($backFrom, $version) <= 0)) {
            throw new \InvalidArgumentException('A statement goes back only from a numbered version higher than its own.');
        }
        if ($sizeBytes < 1 || $sizeBytes > self::LARGEST_BYTES) {
            throw new \InvalidArgumentException('A statement names a program of 1 byte to 64 MiB.');
        }
        if (preg_match('/\A[0-9a-f]{64}\z/', $sha256) !== 1) {
            throw new \InvalidArgumentException('A statement names the program\'s SHA-256 in lower-case hexadecimal.');
        }
    }

    /**
     * The bytes the signature is made over: every line before the signature's, each ended by a line feed.
     */
    public function body(): string
    {
        $body = "{$this->firstLine}\nversion {$this->version}\nsize {$this->sizeBytes}\nsha256 {$this->sha256}\n";

        return $this->backFrom === null ? $body : $body."backFrom {$this->backFrom}\n";
    }

    /**
     * The whole statement: its body and the signature's line.
     *
     * @param  string  $signature  The 64-byte Ed25519 signature over {@see body()}, raw.
     *
     * @throws \InvalidArgumentException When the signature is not 64 bytes.
     */
    public function signedWith(string $signature): string
    {
        if (strlen($signature) !== self::SIGNATURE_BYTES) {
            throw new \InvalidArgumentException('An Ed25519 signature is 64 bytes.');
        }

        return $this->body().'signature '.base64_encode($signature)."\n";
    }
}
