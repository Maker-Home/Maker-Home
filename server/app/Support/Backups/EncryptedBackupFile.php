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
 * was made as microseconds since 1970 in UTC, eight bytes big-endian, and the header of libsodium's secret
 * stream (XChaCha20-Poly1305). Then come the parts, each its length as four bytes, big-endian, and the part
 * as the stream encrypted it, with the file's header as its additional data. The last part carries the
 * stream's final tag. So what the backup holds and when it was made are sealed with it: a file renamed,
 * or its description changed, still says what it is, and a header changed does not decrypt. A part
 * changed, swapped, removed or added shows when it is read, a file cut short shows as having no last
 * part, and a file made with another key does not decrypt at its first part. Plain parts are at most
 * {@see PART_BYTES}, so a backup is never held whole in memory.
 *
 * The first form, version 1, said neither what a backup holds nor when it was made, and is not read.
 */
final readonly class EncryptedBackupFile
{
    /** The first bytes of every encrypted backup. */
    public const string MAGIC = 'MHBK';

    /** The version of the format. */
    public const int FORMAT = 2;

    /** The most plain bytes in one part. */
    public const int PART_BYTES = 65536;

    /** Where the stream's own header starts in the file's header. */
    public const int STREAM_HEADER_AT = 4 + 1 + 4 + 1 + 8;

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
     * The header's fields before the stream's own header.
     *
     * @param  int  $keyVersion  The backup key's version.
     * @param  BackupKind  $kind  What it holds.
     * @param  \DateTimeImmutable  $madeAt  When it was made.
     */
    public static function headerStart(int $keyVersion, BackupKind $kind, \DateTimeImmutable $madeAt): string
    {
        $microseconds = (int) $madeAt->format('U') * 1000000 + (int) $madeAt->format('u');

        return self::MAGIC.chr(self::FORMAT).pack('N', $keyVersion).chr(self::kindByte($kind)).pack('J', $microseconds);
    }
}
