<?php

declare(strict_types=1);

namespace App\Support\Files;

/**
 * Writes the stored files of a backup as one stream (docs/design.md OPS-3, OPS-30, SEC-17), each file in
 * the form its storage provider keeps it, so a file kept encrypted stays under its own key and the whole
 * stream is then sealed with the backups' key by the writer it is handed to.
 *
 * The form: {@see MAGIC}; then for each file the byte `F`, its description (four bytes of length,
 * big-endian, then JSON: the provider's record, the location, and the size and SHA-256 its record holds of
 * what is kept), its bytes in parts (each four bytes of length and the part, a part of no length ending
 * them) and one byte saying what was read: {@see WHOLE} when the bytes are what its record says,
 * {@see NOT_AS_RECORDED} when they are not, {@see NOT_READ} when its provider did not give them; and the
 * byte `Z` at the end. Every file of the backup's database is in the stream, whether or not its bytes
 * could be read, so a restore can tell a file the backup holds from one it says it could not read.
 */
final class FileArchiveWriter
{
    /** What the stream begins with. */
    public const string MAGIC = "MHSF\x01";

    /** The bytes are what the file's record says. */
    public const string WHOLE = 'W';

    /** Bytes were read and are not what the record says. */
    public const string NOT_AS_RECORDED = 'D';

    /** The provider did not give the bytes. */
    public const string NOT_READ = 'U';

    /** How many files are written. */
    private int $files = 0;

    /** How many of them were written whole. */
    private int $whole = 0;

    /** How many bytes of files were written. */
    private int $bytes = 0;

    /**
     * Write the beginning of the stream.
     *
     * @param  \Closure(string): void  $write  Takes the stream's bytes, in order.
     */
    public function __construct(private readonly \Closure $write)
    {
        ($this->write)(self::MAGIC);
    }

    /**
     * Write one file.
     *
     * @param  int  $providerRecordId  The record of the provider that keeps it.
     * @param  string  $location  Where that provider keeps it.
     * @param  int  $sizeBytes  The size of what is kept, as its record says.
     * @param  string  $sha256  The SHA-256 of what is kept, in hex, as its record says.
     * @param  ?iterable<string>  $parts  What the provider gave, a part at a time; null when it gave
     *                                    nothing. A read that throws part way is written as not as
     *                                    recorded.
     * @return string What was written of it: {@see WHOLE}, {@see NOT_AS_RECORDED} or {@see NOT_READ}.
     */
    public function file(int $providerRecordId, string $location, int $sizeBytes, string $sha256, ?iterable $parts): string
    {
        $description = json_encode(['provider' => $providerRecordId, 'location' => $location, 'sizeBytes' => $sizeBytes, 'sha256' => $sha256], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        ($this->write)('F'.pack('N', strlen($description)).$description);
        $digest = hash_init('sha256');
        $size = 0;
        $status = $parts === null ? self::NOT_READ : null;
        try {
            foreach ($parts ?? [] as $part) {
                if ($part === '') {
                    continue;
                }
                ($this->write)(pack('N', strlen($part)).$part);
                hash_update($digest, $part);
                $size += strlen($part);
            }
        } catch (\RuntimeException) {
            $status = self::NOT_AS_RECORDED;
        }
        $status ??= $size === $sizeBytes && hash_equals($sha256, hash_final($digest)) ? self::WHOLE : self::NOT_AS_RECORDED;
        ($this->write)(pack('N', 0).$status);
        $this->files++;
        $this->bytes += $size;
        if ($status === self::WHOLE) {
            $this->whole++;
        }

        return $status;
    }

    /**
     * Write the end of the stream.
     *
     * @return array{files: int, whole: int, bytes: int} How many files were written, how many whole, and
     *                                                   how many of their bytes.
     */
    public function finish(): array
    {
        ($this->write)('Z');

        return ['files' => $this->files, 'whole' => $this->whole, 'bytes' => $this->bytes];
    }
}
