<?php

declare(strict_types=1);

namespace App\Support\Backups;

use App\Enums\Integrations\BackupKind;

/**
 * The form of an encrypted backup file (docs/design.md OPS-3, OPS-30): what {@see EncryptedBackupWriter}
 * writes and {@see EncryptedBackupReader} reads.
 *
 * The file opens with a header: the four bytes `MHBK`, the format's version as one byte, the version of
 * the backup key as four bytes, big-endian, what the backup holds as one byte ({@see kindByte()}), when it
 * was made as microseconds since 1970 in UTC, eight bytes big-endian, the version of the code that made
 * it as the twenty bytes of its commit, all zero when it was not known, and the header of libsodium's
 * secret stream (XChaCha20-Poly1305). A restore needs the code whose migrations and plugins match the
 * backup, and the code's version is read from the backup itself, not from the host that made it. Then come the parts, each its length as four bytes, big-endian, and the part
 * as the stream encrypted it, with the file's header as its additional data. The last part carries the
 * stream's final tag. So what the backup holds and when it was made are sealed with it: a file renamed,
 * or its description changed, still says what it is, and a header changed does not decrypt. A part
 * changed, swapped, removed or added shows when it is read, a file cut short shows as having no last
 * part, and a file made with another key does not decrypt at its first part. Plain parts are at most
 * {@see PART_BYTES}, so a backup is never held whole in memory.
 *
 * The first form, version 1, said neither what a backup holds nor when it was made, and is not read. The
 * second, version 2, has no code's version, and is read as one whose version is not known.
 */
final readonly class EncryptedBackupFile
{
    /** The first bytes of every encrypted backup. */
    public const string MAGIC = 'MHBK';

    /** The version of the format. */
    public const int FORMAT = 3;

    /** The version of the format before the code's version was written. */
    public const int FORMAT_WITHOUT_CODE_VERSION = 2;

    /** Where the code's version starts in the header. */
    public const int CODE_VERSION_AT = 4 + 1 + 4 + 1 + 8;

    /** The length of the code's version: a commit's SHA-1. */
    public const int CODE_VERSION_BYTES = 20;

    /** The most plain bytes in one part. */
    public const int PART_BYTES = 65536;

    /** Where the stream's own header starts in the file's header. */
    public const int STREAM_HEADER_AT = self::CODE_VERSION_AT + self::CODE_VERSION_BYTES;

    /** The length of the file's header, in bytes. */
    public const int HEADER_BYTES = self::STREAM_HEADER_AT + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES;

    /**
     * The byte a kind of backup is written as.
     *
     * @param  BackupKind  $kind  What the backup holds.
     * @return int<1, 3>
     */
    public static function kindByte(BackupKind $kind): int
    {
        return match ($kind) {
            BackupKind::Database => 1,
            BackupKind::AuditTrail => 2,
            BackupKind::StoredFiles => 3,
        };
    }

    /**
     * The kind a byte names; null for a byte that names none.
     *
     * @param  int  $byte  The byte as read.
     */
    public static function kindOf(int $byte): ?BackupKind
    {
        return match ($byte) {
            1 => BackupKind::Database,
            2 => BackupKind::AuditTrail,
            3 => BackupKind::StoredFiles,
            default => null,
        };
    }

    /**
     * The length of the header of a format, the stream's own header included.
     *
     * @param  int  $format  The format's version: {@see FORMAT} or {@see FORMAT_WITHOUT_CODE_VERSION}.
     */
    public static function headerBytes(int $format): int
    {
        return ($format === self::FORMAT_WITHOUT_CODE_VERSION ? self::CODE_VERSION_AT : self::STREAM_HEADER_AT) + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES;
    }

    /**
     * The header's fields before the stream's own header.
     *
     * @param  int  $keyVersion  The backup key's version.
     * @param  BackupKind  $kind  What it holds.
     * @param  \DateTimeImmutable  $madeAt  When it was made.
     * @param  ?string  $codeVersion  The commit of the code that made it, forty hex digits; null when not known.
     *
     * @throws \InvalidArgumentException When the code's version is not forty hex digits.
     */
    public static function headerStart(int $keyVersion, BackupKind $kind, \DateTimeImmutable $madeAt, ?string $codeVersion = null): string
    {
        $microseconds = (int) $madeAt->format('U') * 1000000 + (int) $madeAt->format('u');
        if ($codeVersion !== null && preg_match('/^[0-9a-f]{40}$/D', $codeVersion) !== 1) {
            throw new \InvalidArgumentException('A code\'s version is a commit, forty hex digits.');
        }

        return self::MAGIC.chr(self::FORMAT).pack('N', $keyVersion).chr(self::kindByte($kind)).pack('J', $microseconds)
            .($codeVersion === null ? str_repeat("\0", self::CODE_VERSION_BYTES) : (string) hex2bin($codeVersion));
    }

    /**
     * The code's version a header carries, as forty hex digits; null when it carries none.
     *
     * @param  string  $header  The whole header.
     */
    public static function codeVersionIn(string $header): ?string
    {
        if (ord($header[4]) !== self::FORMAT) {
            return null;
        }
        $bytes = substr($header, self::CODE_VERSION_AT, self::CODE_VERSION_BYTES);

        return $bytes === str_repeat("\0", self::CODE_VERSION_BYTES) ? null : bin2hex($bytes);
    }
}
