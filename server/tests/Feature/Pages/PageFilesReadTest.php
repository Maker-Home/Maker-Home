<?php

declare(strict_types=1);

namespace Tests\Feature\Pages;

use App\Models\Files\StoredFile;
use App\Models\Pages\PageFile;
use App\Services\Pages\PageFiles;
use App\Support\Pages\PageFileName;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

/**
 * Reading a page's files while one is replaced (docs/design.md CNT-3): the page files are read first and
 * then the stored files they name, so a file replaced between the two reads is left out of the answer
 * and is never paired with bytes it no longer holds, and the read never fails.
 */
final class PageFilesReadTest extends PagesTestCase
{
    public function test_a_file_replaced_between_the_two_reads_is_left_out_and_the_read_does_not_fail(): void
    {
        $page = $this->pages->page();
        $this->pages->file($page, 'hall.png');
        $files = $this->app->make(PageFiles::class);
        $armed = true;
        DB::listen(function (QueryExecuted $query) use (&$armed, $files, $page): void {
            if (! $armed || ! str_starts_with(strtolower($query->sql), 'select') || (! str_contains($query->sql, 'page_files') && ! str_contains($query->sql, 'stored_files'))) {
                return;
            }
            // The first of the two reads has run: another request replaces the file and commits.
            $armed = false;
            $content = new \SplTempFileObject;
            $content->fwrite($this->picture());
            $content->rewind();
            $this->assertIsArray($files->put($page, new PageFileName('hall.png'), $content, null));
        });

        $listed = $files->of($page);

        $this->assertFalse($armed, 'The file was replaced during the read.');
        foreach ($listed as [$file, $stored]) {
            $this->assertInstanceOf(PageFile::class, $file);
            $this->assertInstanceOf(StoredFile::class, $stored);
            $this->assertSame($file->stored_file_id, $stored->id, 'A file is listed only with the bytes it holds.');
        }
        $this->assertSame([], $listed, 'The file replaced meanwhile is left out of this read.');
        $this->assertCount(1, $files->of($page), 'The next read lists it with its new bytes.');
    }
}
