<?php

declare(strict_types=1);

namespace App\Support\Backups;

use App\Enums\Integrations\BackupType;

/**
 * Writes one encrypted backup file as its bytes arrive (docs/design.md OPS-3, OPS-30), in the form
 * {@see EncryptedBackupFile} describes: what it is given is encrypted a part at a time and written, and
 * nothing unencrypted reaches the disk. The SHA-256 of the file is taken as it is written. What the
 * backup holds, when it was made and the version of the code that made it are written in the sealed
 * header.
 */
final class EncryptedBackupWriter
{
    /** The file, until it is closed. */
    private ?\SplFileObject $file;

    /** The secret stream's state. */
    private string $state;

    /** The file's header, every part's additional data. */
    private readonly string $header;

    /** Plain bytes waiting to fill a part. */
    private string $waiting = '';

    /** The digest of the file so far. */
    private readonly \HashContext $digest;

    /** The file's size so far, in bytes. */
    private int $size = 0;

    /** Whether the last part has been written. */
    private bool $finished = false;

    /**
     * Make the file and write its header.
     *
     * @param  string  $path  The file to make; it must not exist.
     * @param  BackupKey  $key  The backup key, always the current one.
     * @param  BackupType  $type  What the backup holds.
     * @param  \DateTimeImmutable  $madeAt  When it was made.
     * @param  ?string  $codeVersion  The commit of the code that makes it; null when not known.
     *
     * @throws BackupFailure When the file cannot be made.
     */
    public function __construct(private readonly string $path, BackupKey $key, BackupType $type, \DateTimeImmutable $madeAt, ?string $codeVersion = null)
    {
        try {
            $this->file = new \SplFileObject($path, 'xb');
        } catch (\RuntimeException $refused) {
            throw new BackupFailure('The encrypted backup file could not be created in the temporary folder.', 0, $refused);
        }
        $this->digest = hash_init('sha256');
        [$this->state, $streamHeader] = sodium_crypto_secretstream_xchacha20poly1305_init_push($key->streamKey());
        $this->header = EncryptedBackupFile::headerStart($key->version, $type, $madeAt, $codeVersion).$streamHeader;
        $this->put($this->header);
    }

    /**
     * Take more of the backup's plain bytes.
     *
     * @param  string  $bytes  The bytes, in order.
     *
     * @throws \LogicException When the file is already finished.
     * @throws BackupFailure When the file cannot be written.
     */
    public function write(string $bytes): void
    {
        if ($this->finished) {
            throw new \LogicException('The encrypted backup file is finished.');
        }
        $this->waiting .= $bytes;
        while (strlen($this->waiting) >= EncryptedBackupFile::PART_BYTES) {
            $this->part(substr($this->waiting, 0, EncryptedBackupFile::PART_BYTES), SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE);
            $this->waiting = substr($this->waiting, EncryptedBackupFile::PART_BYTES);
        }
    }

    /**
     * Write the last part and close the file.
     *
     * @return array{sizeBytes: int, sha256: string} The file's size and its SHA-256 in hex.
     *
     * @throws \LogicException When the file is already finished.
     * @throws BackupFailure When the file cannot be written.
     */
    public function finish(): array
    {
        if ($this->finished) {
            throw new \LogicException('The encrypted backup file is finished.');
        }
        $this->part($this->waiting, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL);
        $this->waiting = '';
        $this->finished = true;
        $closed = $this->file?->fflush() ?? false;
        $this->file = null;
        if (! $closed) {
            throw new BackupFailure('The encrypted backup file could not be closed.');
        }

        return ['sizeBytes' => $this->size, 'sha256' => hash_final($this->digest)];
    }

    /**
     * Close the file without finishing it, as when the backup failed; the caller removes it.
     */
    public function abandon(): void
    {
        $this->finished = true;
        $this->file = null;
    }

    /**
     * The file it writes.
     */
    public function path(): string
    {
        return $this->path;
    }

    /**
     * Encrypt and write one part.
     *
     * @param  string  $plain  The part's plain bytes.
     * @param  int  $tag  The stream's tag for it.
     *
     * @throws BackupFailure When it cannot be written.
     */
    private function part(string $plain, int $tag): void
    {
        $sealed = sodium_crypto_secretstream_xchacha20poly1305_push($this->state, $plain, $this->header, $tag);
        $this->put(pack('N', strlen($sealed)).$sealed);
    }

    /**
     * Write bytes to the file and to the digest.
     *
     * @param  string  $bytes  The bytes.
     *
     * @throws BackupFailure When they cannot all be written.
     */
    private function put(string $bytes): void
    {
        $written = $this->file?->fwrite($bytes);
        if ($written !== strlen($bytes)) {
            throw new BackupFailure('The encrypted backup file could not be written: the temporary folder may be full.');
        }
        hash_update($this->digest, $bytes);
        $this->size += $written;
    }
}
