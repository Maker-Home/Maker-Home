<?php

declare(strict_types=1);

namespace Tests\Unit\Api;

use App\Http\Middleware\LimitRequestSize;
use PHPUnit\Framework\TestCase;

/**
 * The API server's PHP reads no body into files and drops no field of a body the layer would take
 * (docs/design.md SEC-17, SEC-48): its pool turns uploads off and reads a body up to the layer's own
 * largest request by default.
 */
final class ServerPoolBodyTest extends TestCase
{
    public function test_the_servers_pool_turns_uploads_off_and_reads_a_body_as_large_as_the_layer_takes(): void
    {
        $pool = (string) file_get_contents(dirname(__DIR__, 4).'/dev/phpFpmServer.conf');

        $this->assertStringContainsString("php_admin_flag[file_uploads] = off\n", $pool);
        if (preg_match('/^php_admin_value\[post_max_size\] = (\d+)M$/m', $pool, $size) !== 1) {
            $this->fail('The server\'s pool does not say how large a body PHP reads.');
        }
        $this->assertGreaterThanOrEqual(LimitRequestSize::DEFAULT_BYTES, (int) $size[1] * 1024 * 1024);
    }
}
