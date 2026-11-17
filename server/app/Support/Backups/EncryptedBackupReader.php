<?php

declare(strict_types=1);

namespace App\Support\Backups;

use App\Enums\Integrations\BackupType;

/**
 * Reads one encrypted backup file a part at a time (docs/design.md OPS-30, OPS-35), in the form
 * {@see EncryptedBackupFile} describes, so a backup is decrypted as a stream and never written to disk
 * unencrypted. Every way a backup is read goes through it: the restore test, a restore into a named
 * database and a decryption to standard output.
 *
 * The key is the one of the version the file names, among the keys held. The first part is read when
 * the file is opened, so what the header says the backup holds and when it was made is proven by the
 * key before anyone is told it; a backup of another type than the one asked for is refused there.
 *
 * Each way the file can be wrong is said plainly: not a backup at all, of the first form, made with a
 * version of the key that is not held, not decrypting with the key (the wrong key, or the file changed at
 * its header or first part), not what was asked for, changed later on, cut short before its last part, or
 * carrying bytes after it.
 */
final class EncryptedBackupReader
{
    /** What the backup holds. */
    public readonly BackupType $type;

    /** When the backup was made, in UTC. */
    public readonly \DateTimeImmutable $madeAt;

    /** The version of the key it was made with. */
    public readonly int $keyVersion;

    /** The commit of the code that made it, forty hex digits; null when the backup does not say. */
    public readonly ?string $codeVersion;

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

    /** The first part's plain bytes, read when the file was opened and not yet given; null once given. */
    private ?string $first;

    /**
     * Open the file, read its header and its first part.
     *
     * @param  string  $path  The file.
     * @param  BackupKeys  $keys  The keys held.
     * @param  ?BackupType  $expected  What it must hold; anything when null.
     *
     * @throws BackupFailure When it cannot be opened, is not an encrypted backup of this form, was made
     *                       with a version of the key not held, does not decrypt, or holds another type.
     */
    public function __construct(string $path, BackupKeys $keys, ?BackupType $expected = null)
    {
        try {
            $this->file = new \SplFileObject($path, 'rb');
        } catch (\RuntimeException $refused) {
            throw new BackupFailure('The backup file could not be opened.', 0, $refused);
        }
        $start = $this->take(strlen(EncryptedBackupFile::MAGIC) + 1);
        if ($start === null || ! str_starts_with($start, EncryptedBackupFile::MAGIC)) {
            $this->close();
            throw new BackupFailure('The file is not an encrypted backup of this system.');
        }
        $format = ord($start[4]);
        if ($format !== EncryptedBackupFile::FORMAT && $format !== EncryptedBackupFile::FORMAT_WITHOUT_CODE_VERSION) {
            $this->close();
            throw new BackupFailure('The backup is in a form of the backup file that this system does not read: it does not say under its seal what it holds or when it was created.');
        }
        $rest = $this->take(EncryptedBackupFile::headerBytes($format) - strlen($start));
        if ($rest === null) {
            $this->close();
            throw new BackupFailure('The file is not an encrypted backup of this system.');
        }
        $header = $start.$rest;
        $this->codeVersion = EncryptedBackupFile::codeVersionIn($header);
        $this->keyVersion = self::number('N', substr($header, 5, 4));
        $key = $keys->forVersion($this->keyVersion);
        if ($key === null) {
            $this->close();
            throw new BackupFailure("The backup was created with version {$this->keyVersion} of the backup key, which neither MH_BACKUP_KEY (version {$keys->current->version}) nor MH_BACKUP_KEY_PREVIOUS holds here.");
        }
        $type = EncryptedBackupFile::typeOf(ord($header[9]));
        $microseconds = self::number('J', substr($header, 10, 8));
        $madeAt = \DateTimeImmutable::createFromFormat('U.u', sprintf('%d.%06d', intdiv($microseconds, 1000000), $microseconds % 1000000));
        $this->header = $header;
        $this->state = sodium_crypto_secretstream_xchacha20poly1305_init_pull(substr($header, EncryptedBackupFile::headerBytes($format) - SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES), $key->streamKey());
        $this->first = $this->pull();
        if ($type === null || $madeAt === false) {
            $this->close();
            throw new BackupFailure('The backup\'s sealed header names nothing this system makes.');
        }
        if ($expected !== null && $type !== $expected) {
            $this->close();
            throw new BackupFailure("The backup holds the {$type->words()}, not the {$expected->words()}.");
        }
        $this->type = $type;
        $this->madeAt = $madeAt->setTimezone(new \DateTimeZone('UTC'));
    }

    /**
     * The next part's plain bytes; null once the last part has been read.
     *
     * @throws BackupFailure When the file does not decrypt, was changed, was cut short or runs on.
     */
    public function next(): ?string
    {
        if ($this->first !== null) {
            $first = $this->first;
            $this->first = null;

            return $first;
        }

        return $this->finished ? null : $this->pull();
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
     * Read and decrypt one part.
     *
     * @throws BackupFailure When it does not decrypt, the file ends or runs on.
     */
    private function pull(): string
    {
        $length = $this->take(4);
        if ($length === null) {
            $this->close();
            throw new BackupFailure('The backup file ends before its last part: it was cut short.');
        }
        $bytes = self::number('N', $length);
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
                ? 'The backup file was changed after it was created: a part of it does not decrypt.'
                : 'The backup does not decrypt with the backup key of its version: the key is not the one it was created with, or the file was changed.');
        }
        $this->started = true;
        [$plain, $tag] = $opened;
        if ($tag === SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL) {
            $more = $this->file?->fread(1);
            $this->close();
            if ($more !== false && $more !== '' && $more !== null) {
                throw new BackupFailure('The backup file carries bytes after its last part: it was changed.');
            }
        }

        return $plain;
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

    /**
     * A big-endian number from its bytes.
     *
     * @param  string  $format  `N` for four bytes, `J` for eight.
     * @param  string  $bytes  The bytes.
     */
    private static function number(string $format, string $bytes): int
    {
        $unpacked = unpack($format, $bytes);

        return is_array($unpacked) && is_int($unpacked[1] ?? null) ? $unpacked[1] : 0;
    }
}
