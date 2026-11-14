<?php

declare(strict_types=1);

namespace App\Support\Files;

/**
 * Writes the stored files of a backup as one stream (docs/design.md OPS-3, OPS-30, SEC-17), each file in
 * the form its storage plugin keeps it, so a file kept encrypted stays under its own key and the whole
 * stream is then sealed with the backups' key by the writer it is handed to.
 *
 * The form: {@see MAGIC}; then for each file the byte `F`, its description (four bytes of length,
 * big-endian, then JSON: the plugin's record, the location, and the size and SHA-256 its record holds of
 * what is kept), its bytes in parts (each four bytes of length and the part, a part of no length ending
 * them) and one byte saying what was read: {@see WHOLE} when the bytes are what its record says,
 * {@see NOT_AS_RECORDED} when they are not, {@see NOT_READ} when its plugin did not give them; and the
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

    /** The plugin did not give the bytes. */
    public const string NOT_READ = 'U';

    /** The most bytes read of a file at a time. */
    private const int PART_BYTES = 65536;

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
     * Write one file, reading it from its start.
     *
     * Only the reading is guarded: whatever reading the file throws, a notice of a failing disk that
     * Laravel throws as an `ErrorException` among them, ends the file as {@see NOT_AS_RECORDED} and the
     * stream goes on with the next file. A write of the stream that fails is not caught.
     *
     * @param  int  $pluginRecordId  The record of the plugin that keeps it.
     * @param  string  $location  Where that plugin keeps it.
     * @param  int  $sizeBytes  The size of what is kept, as its record says.
     * @param  string  $sha256  The SHA-256 of what is kept, in hex, as its record says.
     * @param  ?\SplFileObject  $kept  What the plugin gave; null when it gave nothing.
     * @return string What was written of it: {@see WHOLE}, {@see NOT_AS_RECORDED} or {@see NOT_READ}.
     */
    public function file(int $pluginRecordId, string $location, int $sizeBytes, string $sha256, ?\SplFileObject $kept): string
    {
        $description = json_encode(['plugin' => $pluginRecordId, 'location' => $location, 'sizeBytes' => $sizeBytes, 'sha256' => $sha256], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        ($this->write)('F'.pack('N', strlen($description)).$description);
        $digest = hash_init('sha256');
        $size = 0;
        $status = $kept === null ? self::NOT_READ : null;
        $first = true;
        while ($status === null) {
            try {
                $part = self::nextPart($kept, $first);
            } catch (\Throwable) {
                $status = self::NOT_AS_RECORDED;

                break;
            }
            $first = false;
            if ($part === null) {
                break;
            }
            ($this->write)(pack('N', strlen($part)).$part);
            hash_update($digest, $part);
            $size += strlen($part);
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

    /**
     * The next part of a kept file that holds bytes; null at its end.
     *
     * @param  ?\SplFileObject  $kept  The file, given.
     * @param  bool  $first  Whether it is read from its start.
     *
     * @throws \RuntimeException When a read answers that it failed.
     */
    private static function nextPart(?\SplFileObject $kept, bool $first): ?string
    {
        if ($kept === null) {
            return null;
        }
        if ($first) {
            $kept->rewind();
        }
        if ($kept->eof()) {
            return null;
        }
        $part = $kept->fread(self::PART_BYTES);
        if ($part === false) {
            throw new \RuntimeException('The stored file could not be read.');
        }

        return $part === '' ? null : $part;
    }
}
