<?php

declare(strict_types=1);

namespace App\Support\Files;

/**
 * Reads the stored files of a backup, in the form {@see FileArchiveWriter} writes, one file at a time
 * (docs/design.md OPS-30, OPS-35). Each file's bytes are handed on as they are read and never held whole,
 * and their size and SHA-256 are taken as they pass, so what a backup holds of a file is proven against
 * the size and the fingerprint its record holds. A stream that is not of the form, cut short or running on
 * after its end is said plainly.
 */
final class FileArchiveReader
{
    /** What is read and not used yet. */
    private string $buffer = '';

    /** Whether the stream's end has been read. */
    private bool $ended = false;

    /**
     * Read the beginning of the stream.
     *
     * @param  \Closure(): ?string  $next  The stream's next bytes; null once it has given them all.
     *
     * @throws \UnexpectedValueException When it does not begin as the form does.
     */
    public function __construct(private readonly \Closure $next)
    {
        if ($this->take(strlen(FileArchiveWriter::MAGIC)) !== FileArchiveWriter::MAGIC) {
            throw new \UnexpectedValueException('The stored files of the backup are not in the form this system writes.');
        }
    }

    /**
     * The next file, its bytes handed to a sink as they are read; null once every file has been read.
     *
     * @param  ?\Closure(string): void  $sink  Takes the file's bytes, a part at a time; none are kept when
     *                                         null.
     *
     * @throws \UnexpectedValueException When the stream is not of the form, is cut short or runs on.
     */
    public function next(?\Closure $sink = null): ?ArchivedFile
    {
        if ($this->ended) {
            return null;
        }
        $mark = $this->take(1);
        if ($mark === 'Z') {
            $this->ended = true;
            if ($this->take(1, true) !== '') {
                throw new \UnexpectedValueException('The stored files of the backup run on after their end.');
            }

            return null;
        }
        if ($mark !== 'F') {
            throw new \UnexpectedValueException('The stored files of the backup are not in the form this system writes.');
        }
        $description = json_decode($this->take($this->length()), true);
        if (! is_array($description) || ! is_int($description['provider'] ?? null) || ! is_string($description['location'] ?? null) || ! is_int($description['sizeBytes'] ?? null) || ! is_string($description['sha256'] ?? null)) {
            throw new \UnexpectedValueException('A stored file of the backup is described in a form this system does not write.');
        }
        $digest = hash_init('sha256');
        $size = 0;
        for ($length = $this->length(); $length > 0; $length = $this->length()) {
            $part = $this->take($length);
            hash_update($digest, $part);
            $size += $length;
            if ($sink !== null) {
                $sink($part);
            }
        }
        $status = $this->take(1);
        if (! in_array($status, [FileArchiveWriter::WHOLE, FileArchiveWriter::NOT_AS_RECORDED, FileArchiveWriter::NOT_READ], true)) {
            throw new \UnexpectedValueException('A stored file of the backup ends in a form this system does not write.');
        }

        return new ArchivedFile($description['provider'], $description['location'], $description['sizeBytes'], $description['sha256'], $status, $size, hash_final($digest));
    }

    /**
     * A length of four bytes, big-endian.
     *
     * @throws \UnexpectedValueException When the stream is cut short.
     */
    private function length(): int
    {
        $read = unpack('N', $this->take(4));

        return is_array($read) && is_int($read[1] ?? null) ? $read[1] : throw new \UnexpectedValueException('The stored files of the backup are cut short.');
    }

    /**
     * The stream's next bytes.
     *
     * @param  int  $count  How many.
     * @param  bool  $mayEnd  Whether fewer may be answered at the stream's end.
     *
     * @throws \UnexpectedValueException When the stream ends first and they may not.
     */
    private function take(int $count, bool $mayEnd = false): string
    {
        while (strlen($this->buffer) < $count) {
            $more = ($this->next)();
            if ($more === null) {
                if ($mayEnd) {
                    break;
                }
                throw new \UnexpectedValueException('The stored files of the backup are cut short.');
            }
            $this->buffer .= $more;
        }
        $taken = substr($this->buffer, 0, $count);
        $this->buffer = substr($this->buffer, strlen($taken));

        return $taken;
    }
}
