<?php

declare(strict_types=1);

namespace App\Support\Files;

/**
 * Writes one stored file encrypted as its bytes arrive (docs/design.md SEC-4, SEC-17), so nothing of a
 * file kept encrypted reaches a disk unencrypted; the request that carried it was held in memory by the
 * web server and PHP before it got here ({@see FileIntake}). Each file has a key of its own, which the
 * core keeps under the keyring beside the file's record, so a replaced master key encrypts again only
 * that key and never the file.
 *
 * The form: the four bytes {@see MAGIC}, the secret stream's header, then the file in parts of
 * {@see PART_BYTES}, each written as its sealed length (four bytes, big-endian) and the part sealed with
 * XChaCha20-Poly1305 as libsodium's secret stream seals it, the magic as every part's additional data.
 * The last part carries the stream's final tag, so a file cut short, changed or carrying more after its
 * end is told from a whole one ({@see EncryptedFileReader}). The SHA-256 and the size of what is written
 * are taken as it is written.
 */
final class EncryptedFileWriter
{
    /** What every encrypted stored file begins with. */
    public const string MAGIC = 'MHF1';

    /** The plain bytes of each part but the last. */
    public const int PART_BYTES = 65536;

    /** The length of a file key, in bytes. */
    public const int KEY_BYTES = SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES;

    /** The secret stream's state. */
    private string $state;

    /** Plain bytes waiting to fill a part. */
    private string $waiting = '';

    /** The digest of what is written so far. */
    private readonly \HashContext $digest;

    /** How many bytes are written so far. */
    private int $size = 0;

    /** Whether the last part has been written. */
    private bool $finished = false;

    /**
     * Write the header.
     *
     * @param  \SplFileObject  $out  Where the file is written, empty and open for writing.
     * @param  string  $key  The file's own key, {@see KEY_BYTES} random bytes.
     *
     * @throws \InvalidArgumentException When the key is not of its length.
     * @throws \RuntimeException When the header cannot be written.
     */
    public function __construct(private readonly \SplFileObject $out, #[\SensitiveParameter] string $key)
    {
        if (strlen($key) !== self::KEY_BYTES) {
            throw new \InvalidArgumentException('A file key is '.self::KEY_BYTES.' bytes.');
        }
        $this->digest = hash_init('sha256');
        [$this->state, $header] = sodium_crypto_secretstream_xchacha20poly1305_init_push($key);
        $this->put(self::MAGIC.$header);
    }

    /**
     * Take more of the file's plain bytes.
     *
     * @param  string  $bytes  The bytes, in order.
     *
     * @throws \LogicException When the file is already finished.
     * @throws \RuntimeException When it cannot be written.
     */
    public function write(string $bytes): void
    {
        if ($this->finished) {
            throw new \LogicException('The encrypted file is finished.');
        }
        $this->waiting .= $bytes;
        while (strlen($this->waiting) >= self::PART_BYTES) {
            $this->part(substr($this->waiting, 0, self::PART_BYTES), SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE);
            $this->waiting = substr($this->waiting, self::PART_BYTES);
        }
    }

    /**
     * Write the last part.
     *
     * @return array{sizeBytes: int, sha256: string} The size and the SHA-256, in hex, of what was written.
     *
     * @throws \LogicException When the file is already finished.
     * @throws \RuntimeException When it cannot be written.
     */
    public function finish(): array
    {
        if ($this->finished) {
            throw new \LogicException('The encrypted file is finished.');
        }
        $this->part($this->waiting, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL);
        $this->waiting = '';
        $this->finished = true;
        if (! $this->out->fflush()) {
            throw new \RuntimeException('The encrypted file could not be written: the temporary folder may be full.');
        }

        return ['sizeBytes' => $this->size, 'sha256' => hash_final($this->digest)];
    }

    /**
     * Encrypt and write one part.
     *
     * @param  string  $plain  The part's plain bytes.
     * @param  int  $tag  The stream's tag for it.
     *
     * @throws \RuntimeException When it cannot be written.
     */
    private function part(string $plain, int $tag): void
    {
        $sealed = sodium_crypto_secretstream_xchacha20poly1305_push($this->state, $plain, self::MAGIC, $tag);
        $this->put(pack('N', strlen($sealed)).$sealed);
    }

    /**
     * Write bytes, and count them into the digest.
     *
     * @param  string  $bytes  The bytes.
     *
     * @throws \RuntimeException When they cannot all be written.
     */
    private function put(string $bytes): void
    {
        if ($this->out->fwrite($bytes) !== strlen($bytes)) {
            throw new \RuntimeException('The encrypted file could not be written: the temporary folder may be full.');
        }
        hash_update($this->digest, $bytes);
        $this->size += strlen($bytes);
    }
}
