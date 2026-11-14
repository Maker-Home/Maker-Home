<?php

declare(strict_types=1);

namespace App\Support\Files;

/**
 * Reads one stored file that was kept encrypted, a part at a time (docs/design.md SEC-4, SEC-17), in the
 * form {@see EncryptedFileWriter} describes, so it is decrypted as a stream and never written to disk
 * unencrypted. A file that is not of that form, does not decrypt with its key, was cut short before its
 * last part or carries bytes after it is {@see StoredFileDamaged}.
 */
final readonly class EncryptedFileReader
{
    /** The length of the secret stream's header. */
    private const int HEADER_BYTES = SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES;

    /** The most a sealed part can be: a whole part, and the stream's own bytes. */
    private const int SEALED_LIMIT = EncryptedFileWriter::PART_BYTES + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES;

    /**
     * The file's plain bytes, a part at a time, from its start.
     *
     * @param  \SplFileObject  $in  The encrypted file.
     * @param  string  $key  Its own key.
     * @return \Generator<int, string>
     *
     * @throws StoredFileDamaged When it is not whole and as it was written.
     */
    public static function parts(\SplFileObject $in, #[\SensitiveParameter] string $key): \Generator
    {
        $in->rewind();
        $start = self::exactly($in, strlen(EncryptedFileWriter::MAGIC) + self::HEADER_BYTES);
        if ($start === null || ! str_starts_with($start, EncryptedFileWriter::MAGIC)) {
            throw new StoredFileDamaged('The stored file is not an encrypted file of this form.');
        }
        try {
            $state = sodium_crypto_secretstream_xchacha20poly1305_init_pull(substr($start, strlen(EncryptedFileWriter::MAGIC)), $key);
        } catch (\SodiumException) {
            throw new StoredFileDamaged('The stored file\'s header is damaged.');
        }
        while (true) {
            $length = self::exactly($in, 4);
            if ($length === null) {
                throw new StoredFileDamaged('The stored file was cut short before its last part.');
            }
            $sealedBytes = unpack('N', $length)[1] ?? 0;
            if (! is_int($sealedBytes) || $sealedBytes < SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES || $sealedBytes > self::SEALED_LIMIT) {
                throw new StoredFileDamaged('A part of the stored file is damaged.');
            }
            $sealed = self::exactly($in, $sealedBytes);
            $opened = $sealed === null ? false : sodium_crypto_secretstream_xchacha20poly1305_pull($state, $sealed, EncryptedFileWriter::MAGIC);
            if (! is_array($opened)) {
                throw new StoredFileDamaged('A part of the stored file does not decrypt with its key.');
            }
            [$plain, $tag] = $opened;
            if ($plain !== '') {
                yield $plain;
            }
            if ($tag === SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL) {
                if (self::exactly($in, 1) !== null) {
                    throw new StoredFileDamaged('The stored file carries bytes after its last part.');
                }

                return;
            }
        }
    }

    /**
     * Exactly so many bytes from the stream, or null when it ends first.
     *
     * @param  \SplFileObject  $in  The stream.
     * @param  int  $length  How many, from 1.
     */
    private static function exactly(\SplFileObject $in, int $length): ?string
    {
        $bytes = '';
        while (strlen($bytes) < $length && ! $in->eof()) {
            $read = $in->fread($length - strlen($bytes));
            if ($read === false) {
                return null;
            }
            $bytes .= $read;
        }

        return strlen($bytes) === $length ? $bytes : null;
    }
}
