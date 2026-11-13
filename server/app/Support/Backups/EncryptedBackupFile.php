<?php

declare(strict_types=1);

namespace App\Support\Backups;

/**
 * The form of an encrypted backup file (docs/design.md OPS-3, OPS-30): what {@see EncryptedBackupWriter}
 * writes and {@see EncryptedBackupReader} reads.
 *
 * The file opens with a header: the four bytes `MHBK`, the format's version as one byte, the version of
 * the backup key as four bytes, big-endian, and the header of libsodium's secret stream
 * (XChaCha20-Poly1305). Then come the parts, each its length as four bytes, big-endian, and the part as
 * the stream encrypted it, with the file's header as its additional data. The last part carries the
 * stream's final tag. So a part changed, swapped, removed or added shows when it is read, a file cut
 * short shows as having no last part, and a file made with another key does not decrypt at its first
 * part. Plain parts are at most {@see PART_BYTES}, so a backup is never held whole in memory.
 */
final readonly class EncryptedBackupFile
{
    /** The first bytes of every encrypted backup. */
    public const string MAGIC = 'MHBK';

    /** The version of the format. */
    public const int FORMAT = 1;

    /** The most plain bytes in one part. */
    public const int PART_BYTES = 65536;

    /** The length of the file's header, in bytes. */
    public const int HEADER_BYTES = 4 + 1 + 4 + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES;
}
