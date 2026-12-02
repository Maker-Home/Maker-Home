<?php

declare(strict_types=1);

namespace Tests\Feature\Documents;

use App\Models\Documents\DocumentFile;
use App\Models\Files\StoredFile;
use App\Services\Documents\DocumentFiles;
use App\Support\ActedBy;
use App\Support\Documents\DocumentFileName;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

/**
 * Reading a document's files while one is replaced (docs/design.md CNT-3, CNT-4): the document files are read first
 * and then the stored files they name, so a file replaced between the two reads is listed with the bytes it held
 * when it was read, which a version keeps, and is never paired with another's, and the read never fails.
 */
final class DocumentFilesReadTest extends DocumentsTestCase
{
    public function test_a_file_replaced_between_the_two_reads_is_listed_with_the_bytes_it_held_and_the_read_does_not_fail(): void
    {
        $document = $this->documents->document();
        $this->documents->file($document, 'hall.png');
        $files = $this->app->make(DocumentFiles::class);
        $armed = true;
        DB::listen(function (QueryExecuted $query) use (&$armed, $files, $document): void {
            if (! $armed || ! str_starts_with(strtolower($query->sql), 'select') || (! str_contains($query->sql, 'document_files') && ! str_contains($query->sql, 'stored_files'))) {
                return;
            }
            // The first of the two reads has run: another request replaces the file and commits.
            $armed = false;
            $content = new \SplTempFileObject;
            $content->fwrite($this->picture());
            $content->rewind();
            $this->assertIsArray($files->put($document, new DocumentFileName('hall.png'), $content, ActedBy::system(), null));
        });

        $listed = $files->of($document);

        $this->assertFalse($armed, 'The file was replaced during the read.');
        $this->assertCount(1, $listed, 'The file replaced meanwhile is listed with the bytes it held when read.');
        foreach ($listed as [$file, $stored]) {
            $this->assertInstanceOf(DocumentFile::class, $file);
            $this->assertInstanceOf(StoredFile::class, $stored);
            $this->assertSame($file->stored_file_id, $stored->id, 'A file is listed only with the bytes it named.');
        }
        $next = $files->of($document);
        $this->assertCount(1, $next);
        $this->assertNotSame($listed[0][1]->id, $next[0][1]->id, 'The next read lists it with its new bytes.');
    }
}
