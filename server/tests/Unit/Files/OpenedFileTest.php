<?php

declare(strict_types=1);

namespace Tests\Unit\Files;

use App\Enums\Files\StoredFileType;
use App\Support\Files\EncryptedFileWriter;
use App\Support\Files\OpenedFile;
use App\Support\Files\StoredFileDamaged;
use PHPUnit\Framework\TestCase;

/**
 * An opened file gives its bytes only as the file its record holds (docs/design.md SEC-17): kept as it is
 * or encrypted, it reads back whole; one whose bytes were changed where they are kept, or that is longer
 * or shorter than its record says, is damaged, and its last part is never given. Read from a byte part
 * way, it gives the rest and is still held to its record from its first byte (HW-15).
 */
final class OpenedFileTest extends TestCase
{
    public function test_a_file_kept_as_it_is_and_one_kept_encrypted_read_back_whole(): void
    {
        $bytes = random_bytes(150_000);
        $key = random_bytes(EncryptedFileWriter::KEY_BYTES);
        $sealed = new \SplFileObject('php://temp', 'w+b');
        $writer = new EncryptedFileWriter($sealed, $key);
        $writer->write($bytes);
        $writer->finish();

        $plain = $this->opened($this->stream($bytes), $bytes, null);
        $encrypted = $this->opened($sealed, $bytes, $key);

        $this->assertSame($bytes, $plain->contents());
        $this->assertSame($bytes, $encrypted->contents());
    }

    public function test_a_changed_file_is_damaged_and_its_last_part_is_never_given(): void
    {
        $bytes = random_bytes(150_000);
        $changed = $bytes;
        $changed[149_999] = chr(ord($changed[149_999]) ^ 1);
        $given = '';

        try {
            foreach ($this->opened($this->stream($changed), $bytes, null)->parts() as $part) {
                $given .= $part;
            }
            $this->fail('A changed file was given whole.');
        } catch (StoredFileDamaged) {
            $this->assertLessThan(strlen($bytes), strlen($given));
        }
    }

    public function test_a_file_longer_or_shorter_than_its_record_says_is_damaged(): void
    {
        $bytes = random_bytes(1000);

        foreach ([$bytes.'x', substr($bytes, 0, -1)] as $kept) {
            try {
                $this->opened($this->stream($kept), $bytes, null)->contents();
                $this->fail('A file of another size was given.');
            } catch (StoredFileDamaged $damaged) {
                $this->assertNotSame('', $damaged->getMessage());
            }
        }
    }

    public function test_a_file_read_from_a_byte_gives_the_rest_and_is_still_proved_whole(): void
    {
        $bytes = random_bytes(150_000);
        $changed = $bytes;
        $changed[10] = chr(ord($changed[10]) ^ 1);
        $given = '';

        $rest = implode('', iterator_to_array($this->opened($this->stream($bytes), $bytes, null)->parts(100_000), false));
        try {
            foreach ($this->opened($this->stream($changed), $bytes, null)->parts(100_000) as $part) {
                $given .= $part;
            }
            $this->fail('A file changed before the byte asked for was given whole from it.');
        } catch (StoredFileDamaged) {
            $this->assertLessThan(50_000, strlen($given));
        }

        $this->assertSame(substr($bytes, 100_000), $rest);
    }

    public function test_a_byte_outside_the_file_is_refused(): void
    {
        $bytes = random_bytes(1000);

        foreach ([-1, 1000, 5000] as $from) {
            try {
                iterator_to_array($this->opened($this->stream($bytes), $bytes, null)->parts($from), false);
                $this->fail("The byte {$from} was taken.");
            } catch (\InvalidArgumentException $refused) {
                $this->assertNotSame('', $refused->getMessage());
            }
        }
    }

    /**
     * An opened file whose record holds some bytes' size and fingerprint.
     *
     * @param  \SplFileObject  $kept  What is kept.
     * @param  string  $recorded  The bytes the record was written for.
     * @param  ?string  $key  The file's key, when kept encrypted.
     */
    private function opened(\SplFileObject $kept, string $recorded, ?string $key): OpenedFile
    {
        return new OpenedFile('F1leId00000000000000aa', StoredFileType::Pdf, strlen($recorded), hash('sha256', $recorded), $kept, $key);
    }

    /**
     * A stream that holds some bytes.
     *
     * @param  string  $bytes  What it holds.
     */
    private function stream(string $bytes): \SplFileObject
    {
        $stream = new \SplFileObject('php://temp', 'w+b');
        $stream->fwrite($bytes);

        return $stream;
    }
}
