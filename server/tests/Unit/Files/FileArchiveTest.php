<?php

declare(strict_types=1);

namespace Tests\Unit\Files;

use App\Support\Files\ArchivedFile;
use App\Support\Files\FileArchiveReader;
use App\Support\Files\FileArchiveWriter;
use Tests\Support\Files\FailingDiskStream;
use Tests\TestCase;

/**
 * The stream of a backup's stored files (docs/design.md OPS-3, OPS-30, OPS-35): each file is written with
 * what was read of it, whole, not as recorded or not read, and reads back with its bytes proven against
 * its record; a file whose disk fails part way through is written as not as recorded and the stream goes
 * on, while a write of the stream that fails is not swallowed; and a stream that is not of the form, is
 * cut short or runs on is refused. The application is booted, so a notice is thrown as Laravel throws it.
 */
final class FileArchiveTest extends TestCase
{
    public function test_each_file_is_written_with_what_was_read_and_reads_back_with_its_bytes_proven(): void
    {
        $large = random_bytes(65536 * 2 + 17);
        $written = [];
        $writer = new FileArchiveWriter(static function (string $bytes) use (&$written): void {
            $written[] = $bytes;
        });

        $statuses = [
            $writer->file(1, 'ab/large', strlen($large), hash('sha256', $large), self::stream($large)),
            $writer->file(1, 'ab/changed', 5, hash('sha256', 'other'), self::stream('bytes')),
            $writer->file(2, 'cd/gone', 9, hash('sha256', 'not given'), null),
            $writer->file(2, 'cd/empty', 0, hash('sha256', ''), self::stream('')),
        ];
        $finished = $writer->finish();
        [$files, $parts] = $this->readAll(implode('', $written));

        $this->assertSame([FileArchiveWriter::WHOLE, FileArchiveWriter::NOT_AS_RECORDED, FileArchiveWriter::NOT_READ, FileArchiveWriter::WHOLE], $statuses);
        $this->assertSame(['files' => 4, 'whole' => 2, 'bytes' => strlen($large) + 5], $finished);
        $this->assertSame(['1/ab/large', '1/ab/changed', '2/cd/gone', '2/cd/empty'], array_map(static fn (ArchivedFile $file): string => $file->key(), $files));
        $this->assertSame([true, false, false, true], array_map(static fn (ArchivedFile $file): bool => $file->isWhole(), $files));
        $this->assertSame($large, $parts[0]);
        $this->assertSame([strlen($large), 5, 0, 0], array_map(static fn (ArchivedFile $file): int => $file->heldBytes, $files));
        $this->assertSame(hash('sha256', 'bytes'), $files[1]->heldSha256);
    }

    public function test_a_file_whose_disk_fails_part_way_is_written_as_not_as_recorded_and_the_next_file_still_whole(): void
    {
        $before = random_bytes(70_000);
        $whole = 'the next file';
        $written = '';
        $writer = new FileArchiveWriter(static function (string $bytes) use (&$written): void {
            $written .= $bytes;
        });

        $failing = $writer->file(1, 'ab/dying', 100_000, hash('sha256', $before.random_bytes(30_000)), FailingDiskStream::give($before));
        $next = $writer->file(1, 'ab/next', strlen($whole), hash('sha256', $whole), self::stream($whole));
        $writer->finish();
        [$files, $parts] = $this->readAll($written);

        $this->assertSame([FileArchiveWriter::NOT_AS_RECORDED, FileArchiveWriter::WHOLE], [$failing, $next]);
        $this->assertSame([FileArchiveWriter::NOT_AS_RECORDED, FileArchiveWriter::WHOLE], [$files[0]->status, $files[1]->status]);
        $this->assertSame([strlen($before), $whole], [$files[0]->heldBytes, $parts[1]]);
    }

    public function test_a_write_of_the_stream_that_fails_is_not_taken_for_a_file_not_read(): void
    {
        $writes = 0;
        $writer = new FileArchiveWriter(static function (string $bytes) use (&$writes): void {
            if (++$writes === 3) {
                throw new \RuntimeException('The temporary folder is full.');
            }
        });

        $this->expectExceptionMessage('The temporary folder is full.');
        $writer->file(1, 'ab/file', 5, hash('sha256', 'bytes'), self::stream('bytes'));
    }

    public function test_a_stream_not_of_the_form_cut_short_or_running_on_is_refused(): void
    {
        $stream = '';
        $writer = new FileArchiveWriter(static function (string $bytes) use (&$stream): void {
            $stream .= $bytes;
        });
        $writer->file(1, 'ab/file', 5, hash('sha256', 'bytes'), self::stream('bytes'));
        $writer->finish();
        $descriptionEnds = strpos($stream, '}') + 1;

        $this->assertRefused('The stored files of the backup are not in the form this system writes.', 'PGDMP'.substr($stream, 5));
        $this->assertRefused('The stored files of the backup are cut short.', substr($stream, 0, -1));
        $this->assertRefused('The stored files of the backup are cut short.', substr($stream, 0, $descriptionEnds + 3));
        $this->assertRefused('The stored files of the backup run on after their end.', $stream.'more');
        $this->assertRefused('The stored files of the backup are not in the form this system writes.', substr($stream, 0, 5).'X'.substr($stream, 6));
        $this->assertRefused('A stored file of the backup ends in a form this system does not write.', substr($stream, 0, -2).'Q'.'Z');
        $badDescription = substr($stream, 0, 6).pack('N', 2).'[]';
        $this->assertRefused('A stored file of the backup is described in a form this system does not write.', $badDescription.pack('N', 0).'W'.'Z');
    }

    /**
     * A file that gives some bytes.
     *
     * @param  string  $bytes  The bytes.
     */
    private static function stream(string $bytes): \SplFileObject
    {
        $stream = new \SplFileObject('php://temp', 'w+b');
        $stream->fwrite($bytes);

        return $stream;
    }

    /**
     * Every file a stream holds, read in small pieces, with each file's bytes.
     *
     * @param  string  $stream  The stream.
     * @return array{0: list<ArchivedFile>, 1: list<string>} The files, and each one's bytes, in order.
     */
    private function readAll(string $stream): array
    {
        $pieces = str_split($stream, 1000);
        $reader = new FileArchiveReader(static function () use (&$pieces): ?string {
            return array_shift($pieces);
        });
        $files = [];
        $parts = [];
        do {
            $bytes = '';
            $file = $reader->next(static function (string $part) use (&$bytes): void {
                $bytes .= $part;
            });
            if ($file !== null) {
                $files[] = $file;
                $parts[] = $bytes;
            }
        } while ($file !== null);

        return [$files, $parts];
    }

    /**
     * Assert that a stream is refused, as it is read through, with a message.
     *
     * @param  string  $message  The refusal.
     * @param  string  $stream  The stream.
     */
    private function assertRefused(string $message, string $stream): void
    {
        try {
            $this->readAll($stream);
            $this->fail('The stream was read: '.$message);
        } catch (\UnexpectedValueException $refused) {
            $this->assertSame($message, $refused->getMessage());
        }
    }
}
