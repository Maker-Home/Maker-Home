<?php

declare(strict_types=1);

namespace App\Support\Backups;

/**
 * Reads one encrypted backup file a part at a time (docs/design.md OPS-30, OPS-35), in the form
 * {@see EncryptedBackupFile} describes, so a backup is decrypted as a stream and never written to disk
 * unencrypted.
 *
 * Each way the file can be wrong is said plainly: not a backup at all, made with another version of the
 * key, not decrypting with this key (the wrong key, or the file changed at its first part), changed
 * later on, cut short before its last part, or carrying bytes after it.
 */
final class EncryptedBackupReader
{
    /** The file, until it is closed. */
    private ?\SplFileObject $file;

    /** The secret stream's state. */
    private string $state;

    /** The file's header, every part's additional data. */
    private readonly string $header;

    /** Whether the last part has been read. */
    private bool $finished = false;

    /** Whether a part has been read. */
    private bool $started = false;

    /**
     * Open the file and read its header.
     *
     * @param  string  $path  The file.
     * @param  BackupKey  $key  The backup key.
     *
     * @throws BackupFailure When it cannot be opened, is not an encrypted backup, or was made with
     *                       another version of the key.
     */
    public function __construct(string $path, BackupKey $key)
    {
        try {
            $this->file = new \SplFileObject($path, 'rb');
        } catch (\RuntimeException $refused) {
            throw new BackupFailure('The backup file could not be opened.', 0, $refused);
        }
        $header = $this->take(EncryptedBackupFile::HEADER_BYTES);
        if ($header === null || ! str_starts_with($header, EncryptedBackupFile::MAGIC) || ord($header[4]) !== EncryptedBackupFile::FORMAT) {
            $this->file = null;
            throw new BackupFailure('The file is not an encrypted backup of this system.');
        }
        $version = unpack('N', substr($header, 5, 4));
        $keyVersion = is_array($version) && is_int($version[1] ?? null) ? $version[1] : 0;
        if ($keyVersion !== $key->version) {
            $this->file = null;
            throw new BackupFailure("The backup was made with version {$keyVersion} of the backup key, and MH_BACKUP_KEY here is version {$key->version}.");
        }
        $this->header = $header;
        $this->state = sodium_crypto_secretstream_xchacha20poly1305_init_pull(substr($header, 9), $key->streamKey());
    }

    /**
     * The next part's plain bytes; null once the last part has been read.
     *
     * @throws BackupFailure When the file does not decrypt, was changed, was cut short or runs on.
     */
    public function next(): ?string
    {
        if ($this->finished) {
            return null;
        }
        $length = $this->take(4);
        if ($length === null) {
            $this->close();
            throw new BackupFailure('The backup file ends before its last part: it was cut short.');
        }
        $unpacked = unpack('N', $length);
        $bytes = is_array($unpacked) && is_int($unpacked[1] ?? null) ? $unpacked[1] : 0;
        $fits = $bytes >= SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES && $bytes <= EncryptedBackupFile::PART_BYTES + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES;
        $sealed = $fits ? $this->take($bytes) : null;
        if ($fits && $sealed === null) {
            $this->close();
            throw new BackupFailure('The backup file ends inside a part: it was cut short.');
        }
        $opened = $sealed === null ? false : sodium_crypto_secretstream_xchacha20poly1305_pull($this->state, $sealed, $this->header);
        if ($opened === false) {
            $this->close();
            throw new BackupFailure($this->started
                ? 'The backup file was changed after it was made: a part of it does not decrypt.'
                : 'The backup does not decrypt with MH_BACKUP_KEY: the key is not the one it was made with, or the file was changed.');
        }
        $this->started = true;
        [$plain, $tag] = $opened;
        if ($tag === SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL) {
            $more = $this->file?->fread(1);
            $this->close();
            if ($more !== false && $more !== '') {
                throw new BackupFailure('The backup file carries bytes after its last part: it was changed.');
            }
        }

        return $plain;
    }

    /**
     * Close the file, read whole or not.
     */
    public function close(): void
    {
        $this->finished = true;
        $this->file = null;
    }

    /**
     * Read exactly so many bytes; null when the file ends first.
     *
     * @param  int  $bytes  How many.
     */
    private function take(int $bytes): ?string
    {
        $read = '';
        while (strlen($read) < $bytes) {
            $chunk = $this->file?->fread(max(1, $bytes - strlen($read)));
            if ($chunk === null || $chunk === false || $chunk === '') {
                return null;
            }
            $read .= $chunk;
        }

        return $read;
    }
}
