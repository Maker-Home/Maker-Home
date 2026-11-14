<?php

declare(strict_types=1);

namespace Tests\Unit\Files;

use App\Support\Files\EncryptedFileReader;
use App\Support\Files\EncryptedFileWriter;
use App\Support\Files\StoredFileDamaged;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A file kept encrypted reads back whole with its key (docs/design.md SEC-4, SEC-17), across many parts
 * and with none, and any other file is damaged: under another key, changed in a part, cut short before
 * its last part, carrying bytes after it, or not of the form at all.
 */
final class EncryptedFileTest extends TestCase
{
    /**
     * Sizes across the parts' edges.
     *
     * @return array<string, array{0: int}>
     */
    public static function sizes(): array
    {
        return ['empty' => [0], 'one byte' => [1], 'one part' => [EncryptedFileWriter::PART_BYTES], 'a part and a byte' => [EncryptedFileWriter::PART_BYTES + 1], 'several parts' => [3 * EncryptedFileWriter::PART_BYTES + 17]];
    }

    #[DataProvider('sizes')]
    public function test_a_file_reads_back_whole_with_its_key(int $size): void
    {
        $key = random_bytes(EncryptedFileWriter::KEY_BYTES);
        $bytes = $size > 0 ? random_bytes($size) : '';

        $sealed = $this->seal($bytes, $key);

        $this->assertSame($bytes, $this->open($sealed, $key));
        $this->assertStringStartsWith(EncryptedFileWriter::MAGIC, $sealed);
    }

    public function test_written_in_pieces_it_reads_back_the_same(): void
    {
        $key = random_bytes(EncryptedFileWriter::KEY_BYTES);
        $out = new \SplFileObject('php://temp', 'w+b');
        $writer = new EncryptedFileWriter($out, $key);
        $bytes = random_bytes(200_000);
        foreach (str_split($bytes, 7_919) as $piece) {
            $writer->write($piece);
        }
        $written = $writer->finish();

        $this->assertSame($bytes, implode('', iterator_to_array(EncryptedFileReader::parts($out, $key), false)));
        $out->rewind();
        $sealed = '';
        while (! $out->eof()) {
            $sealed .= (string) $out->fread(65536);
        }
        $this->assertSame(['sizeBytes' => strlen($sealed), 'sha256' => hash('sha256', $sealed)], $written, 'The size and checksum it gives are those of what it wrote.');
        $this->expectException(\LogicException::class);
        $writer->write('more');
    }

    /**
     * Ways a sealed file can be other than it was written.
     *
     * @return array<string, array{0: \Closure(string, string): array{0: string, 1: string}}>
     */
    public static function damage(): array
    {
        return [
            'another key' => [static fn (string $sealed, string $key): array => [$sealed, random_bytes(EncryptedFileWriter::KEY_BYTES)]],
            'a byte changed in a part' => [static fn (string $sealed, string $key): array => [substr_replace($sealed, chr(ord($sealed[100]) ^ 1), 100, 1), $key]],
            'cut short before its last part' => [static fn (string $sealed, string $key): array => [substr($sealed, 0, -40), $key]],
            'its last part removed whole' => [static fn (string $sealed, string $key): array => [substr($sealed, 0, 4 + 24 + 4 + EncryptedFileWriter::PART_BYTES + 17), $key]],
            'bytes after its end' => [static fn (string $sealed, string $key): array => [$sealed.'x', $key]],
            'not of the form' => [static fn (string $sealed, string $key): array => ['plain text, never sealed', $key]],
        ];
    }

    /**
     * @param  \Closure(string, string): array{0: string, 1: string}  $damage  What is done to it.
     */
    #[DataProvider('damage')]
    public function test_a_file_other_than_it_was_written_is_damaged(\Closure $damage): void
    {
        $key = random_bytes(EncryptedFileWriter::KEY_BYTES);
        [$sealed, $openingKey] = $damage($this->seal(random_bytes(EncryptedFileWriter::PART_BYTES + 500), $key), $key);

        $this->expectException(StoredFileDamaged::class);
        $this->open($sealed, $openingKey);
    }

    public function test_a_key_of_another_length_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new EncryptedFileWriter(new \SplFileObject('php://temp', 'w+b'), 'short');
    }

    /**
     * Seal some bytes.
     *
     * @param  string  $bytes  The file.
     * @param  string  $key  Its key.
     */
    private function seal(string $bytes, string $key): string
    {
        $out = new \SplFileObject('php://temp', 'w+b');
        $writer = new EncryptedFileWriter($out, $key);
        $writer->write($bytes);
        $writer->finish();
        $out->rewind();
        $sealed = '';
        while (! $out->eof()) {
            $sealed .= (string) $out->fread(65536);
        }

        return $sealed;
    }

    /**
     * Read a sealed file back.
     *
     * @param  string  $sealed  The sealed bytes.
     * @param  string  $key  The key.
     */
    private function open(string $sealed, string $key): string
    {
        $in = new \SplFileObject('php://temp', 'w+b');
        $in->fwrite($sealed);

        return implode('', iterator_to_array(EncryptedFileReader::parts($in, $key), false));
    }
}
