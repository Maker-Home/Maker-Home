<?php

declare(strict_types=1);

namespace Tests\Unit\Files;

use App\Enums\Files\StoredFileType;
use App\Support\Files\OpenedFile;
use App\Support\Files\StoredFileDownload;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;

/**
 * A download is an attachment that must not be stored (docs/design.md SEC-17, SEC-62): its type is the
 * one its bytes decided, the browser is told not to guess another and to run nothing of it, and its name
 * carries its type's extension and nothing that could break the header or name a folder.
 */
final class StoredFileDownloadTest extends TestCase
{
    public function test_it_is_an_attachment_that_must_not_be_stored_and_runs_nothing(): void
    {
        $response = $this->download("Report\r\n\"of\"/the/year", StoredFileType::Csv, "a,b\n")->toResponse(new Request);
        ob_start();
        $response->sendContent();
        $body = (string) ob_get_clean();

        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertStringStartsWith('attachment;', (string) $response->headers->get('Content-Disposition'));
        $this->assertStringContainsString('Report of the year.csv', (string) $response->headers->get('Content-Disposition'));
        $this->assertSame('text/csv; charset=utf-8', $response->headers->get('Content-Type'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->assertSame("default-src 'none'; sandbox", $response->headers->get('Content-Security-Policy'));
        $this->assertSame("a,b\n", $body);
    }

    public function test_a_name_in_any_script_is_kept_with_a_plain_one_beside_it_and_an_empty_name_is_the_files_id(): void
    {
        $named = $this->download('Fotografía', StoredFileType::Jpeg, 'x');
        $unnamed = $this->download(" \t", StoredFileType::Png, 'x');

        $this->assertSame('Fotografía.jpg', $named->fileName());
        $this->assertStringContainsString("filename*=utf-8''Fotograf%C3%ADa.jpg", (string) $named->toResponse(new Request)->headers->get('Content-Disposition'));
        $this->assertSame('F1leId00000000000000aa.png', $unnamed->fileName());
    }

    /**
     * A download of some bytes.
     *
     * @param  string  $name  The name it is saved under.
     * @param  StoredFileType  $type  Its type.
     * @param  string  $bytes  What it holds.
     */
    private function download(string $name, StoredFileType $type, string $bytes): StoredFileDownload
    {
        $stream = new \SplFileObject('php://temp', 'w+b');
        $stream->fwrite($bytes);

        return new StoredFileDownload(new OpenedFile('F1leId00000000000000aa', $type, strlen($bytes), hash('sha256', $bytes), $stream, null), $name);
    }
}
