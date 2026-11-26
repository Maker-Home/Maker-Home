<?php

declare(strict_types=1);

namespace Tests\Unit\Files;

use App\Enums\Files\FileRefusalReason;
use App\Enums\Files\StoredFileType;
use App\Models\People\Person;
use App\Support\Files\EncryptedFileReader;
use App\Support\Files\EncryptedFileWriter;
use App\Support\Files\FileIntake;
use App\Support\Files\FilePurpose;
use App\Support\Files\FileRefused;
use App\Support\Files\TakenFile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A file's type is decided from its bytes alone and its size is held to its purpose (docs/design.md
 * SEC-17): each binary type by the bytes it begins with, a text type only when every byte is UTF-8 text
 * with no control character, a character split across two reads is still text, and a file of a purpose
 * kept encrypted is written encrypted and nothing else.
 */
final class FileIntakeTest extends TestCase
{
    /**
     * Files of each binary type, as their first bytes make them.
     *
     * @return array<string, array{0: StoredFileType, 1: string}>
     */
    public static function binaryFiles(): array
    {
        return [
            'png' => [StoredFileType::Png, "\x89PNG\r\n\x1A\n\0\0\0\rIHDR"],
            'jpeg' => [StoredFileType::Jpeg, "\xFF\xD8\xFF\xE0\0\x10JFIF\0"],
            'gif' => [StoredFileType::Gif, 'GIF89a'."\x01\0\x01\0\0\0"],
            'webp' => [StoredFileType::Webp, 'RIFF'."\x24\0\0\0".'WEBPVP8 '],
            'pdf' => [StoredFileType::Pdf, '%PDF-1.7'."\n%\xE2\xE3"],
            'elf' => [StoredFileType::Elf, "\x7FELF\x02\x01\x01\0\0\0\0\0"],
            'webm' => [StoredFileType::Webm, "\x1A\x45\xDF\xA3\x9F\x42\x86\x81\x01\x42\xF7\x81"],
            'mp4' => [StoredFileType::Mp4, "\0\0\0\x20ftypisom\0\0"],
        ];
    }

    #[DataProvider('binaryFiles')]
    public function test_a_binary_type_is_known_by_its_first_bytes(StoredFileType $type, string $head): void
    {
        $bytes = $head.random_bytes(70_000);

        $taken = $this->take($bytes, $this->purpose(StoredFileType::cases()));

        $this->assertInstanceOf(TakenFile::class, $taken);
        $this->assertSame($type, $taken->type);
        $this->assertSame([strlen($bytes), hash('sha256', $bytes)], [$taken->sizeBytes, $taken->sha256]);
        $this->assertSame([$taken->sizeBytes, $taken->sha256], [$taken->keptSizeBytes, $taken->keptSha256], 'A file kept as it is is written as it came.');
    }

    public function test_the_bytes_decide_and_not_what_the_file_says_it_is(): void
    {
        $pictures = $this->purpose([StoredFileType::Png, StoredFileType::Jpeg]);

        $script = $this->take('<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>', $pictures);
        $pdf = $this->take('%PDF-1.4 '.random_bytes(100), $pictures);
        $short = $this->take("\x89PNG", $pictures);

        foreach ([$script, $pdf, $short] as $refused) {
            $this->assertInstanceOf(FileRefused::class, $refused);
            $this->assertSame(FileRefusalReason::TypeNotTaken, $refused->reason);
            $this->assertStringContainsString('png, jpg', $refused->message);
        }
    }

    public function test_text_is_text_only_when_every_byte_is_and_a_character_split_across_reads_is_still_text(): void
    {
        $texts = $this->purpose([StoredFileType::Text]);
        $split = str_repeat('a', 65535)."漢字\tand é\r\n";

        $whole = $this->take($split, $texts);
        $control = $this->take(str_repeat('a', 70_000)."\x07", $texts);
        $broken = $this->take(str_repeat('a', 70_000)."\xC3", $texts);
        $nul = $this->take("text\0more", $texts);
        $binary = $this->take(random_bytes(4096), $texts);

        $this->assertInstanceOf(TakenFile::class, $whole);
        $this->assertSame(StoredFileType::Text, $whole->type);
        foreach ([$control, $broken, $nul, $binary] as $refused) {
            $this->assertInstanceOf(FileRefused::class, $refused);
            $this->assertSame(FileRefusalReason::TypeNotTaken, $refused->reason);
        }
    }

    public function test_a_text_file_is_the_first_text_type_its_purpose_names(): void
    {
        $taken = $this->take("name,count\nfirst,1\n", $this->purpose([StoredFileType::Pdf, StoredFileType::Csv, StoredFileType::Text]));

        $this->assertInstanceOf(TakenFile::class, $taken);
        $this->assertSame(StoredFileType::Csv, $taken->type);
    }

    public function test_a_file_past_its_purposes_size_is_refused_and_an_empty_one_too(): void
    {
        $purpose = $this->purpose([StoredFileType::Text], 100_000);

        $large = $this->take(str_repeat('a', 100_001), $purpose);
        $atLimit = $this->take(str_repeat('a', 100_000), $purpose);
        $empty = $this->take('', $purpose);

        $this->assertInstanceOf(FileRefused::class, $large);
        $this->assertSame(FileRefusalReason::TooLarge, $large->reason);
        $this->assertStringContainsString('97.7 KB', $large->message);
        $this->assertInstanceOf(TakenFile::class, $atLimit);
        $this->assertInstanceOf(FileRefused::class, $empty);
        $this->assertSame(FileRefusalReason::Empty, $empty->reason);
    }

    public function test_a_file_kept_encrypted_is_written_encrypted_and_reads_back_whole(): void
    {
        $key = random_bytes(EncryptedFileWriter::KEY_BYTES);
        $bytes = str_repeat("The plain words of a paper.\n", 10_000);
        $out = new \SplFileObject('php://temp', 'w+b');

        $taken = FileIntake::take($this->stream($bytes), $this->purpose([StoredFileType::Text]), $key, $out);

        $out->rewind();
        $written = '';
        while (! $out->eof()) {
            $written .= (string) $out->fread(65536);
        }
        $this->assertInstanceOf(TakenFile::class, $taken);
        $this->assertStringNotContainsString('The plain words', $written);
        $this->assertSame([strlen($written), hash('sha256', $written)], [$taken->keptSizeBytes, $taken->keptSha256]);
        $this->assertSame([strlen($bytes), hash('sha256', $bytes)], [$taken->sizeBytes, $taken->sha256]);
        $this->assertSame($bytes, implode('', iterator_to_array(EncryptedFileReader::parts($out, $key), false)));
    }

    /**
     * A purpose of the test's own.
     *
     * @param  list<StoredFileType>  $types  What it takes.
     * @param  int  $maxBytes  The largest file it takes.
     */
    private function purpose(array $types, int $maxBytes = 1_000_000): FilePurpose
    {
        return new FilePurpose('testFiles', Person::class, $types, $maxBytes, false);
    }

    /**
     * Take some bytes in for a purpose, kept as they are.
     *
     * @param  string  $bytes  The file.
     * @param  FilePurpose  $purpose  What it is for.
     */
    private function take(string $bytes, FilePurpose $purpose): TakenFile|FileRefused
    {
        return FileIntake::take($this->stream($bytes), $purpose, null, new \SplFileObject('php://temp', 'w+b'));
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
        $stream->rewind();

        return $stream;
    }
}
