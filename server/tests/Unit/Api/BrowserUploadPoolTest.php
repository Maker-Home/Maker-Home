<?php

declare(strict_types=1);

namespace Tests\Unit\Api;

use App\Http\Middleware\LimitRequestSize;
use App\Services\Documents\DocumentFiles;
use App\Services\People\PersonPhotos;
use PHPUnit\Framework\TestCase;

/**
 * The frontend's PHP reads a browser's upload whole (docs/design.md SEC-17, SEC-48): the pool that takes
 * requests reads a file as large as the API layer's largest request and a body as large as the web server
 * lets through. PHP's own defaults, a file of 2 MB and a body of 8 MB, drop a photo taken on a phone
 * before any code sees it.
 */
final class BrowserUploadPoolTest extends TestCase
{
    public function test_the_requests_pool_reads_a_file_as_large_as_the_layer_takes_and_a_body_as_large_as_the_web_server_passes(): void
    {
        $root = dirname(__DIR__, 4);
        $pool = (string) file_get_contents($root.'/dev/phpFpmRequestTemp.conf');
        $file = self::megabytes($pool, '/^php_admin_value\[upload_max_filesize\] = (\d+)M$/m', 'how large a file PHP reads');
        $body = self::megabytes($pool, '/^php_admin_value\[post_max_size\] = (\d+)M$/m', 'how large a body PHP reads');

        $this->assertGreaterThanOrEqual(LimitRequestSize::DEFAULT_BYTES, $file, 'A file the API layer would take is read whole.');
        $this->assertGreaterThanOrEqual(DocumentFiles::MAX_BYTES, $file, 'A document\'s file of the largest size is read whole.');
        $this->assertGreaterThanOrEqual(PersonPhotos::MAX_BYTES, $file, 'A person\'s photo of the largest size is read whole.');
        $this->assertGreaterThan($file, $body, 'A form\'s other fields fit beside its file.');
        foreach (['/dev/site.conf', '/production/site.conf.template'] as $site) {
            $passed = self::megabytes((string) file_get_contents($root.$site), '/^client_max_body_size (\d+)m;$/m', "how large a body {$site} passes");
            $this->assertSame($passed, $body, "PHP reads exactly the body {$site} lets through.");
        }
    }

    /**
     * A size a file states in megabytes, in bytes.
     *
     * @param  string  $text  The file's text.
     * @param  non-empty-string  $pattern  The line that states it, its number captured.
     * @param  string  $what  What the size is, for the failure's words.
     */
    private static function megabytes(string $text, string $pattern, string $what): int
    {
        if (preg_match($pattern, $text, $size) !== 1) {
            self::fail("No line says {$what}.");
        }

        return (int) $size[1] * 1024 * 1024;
    }
}
