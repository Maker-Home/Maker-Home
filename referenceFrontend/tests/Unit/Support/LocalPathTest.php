<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Support\LocalPath;
use PHPUnit\Framework\TestCase;

/**
 * A local path is one on the frontend, and anything that could lead to another host or end a header is the home page.
 */
final class LocalPathTest extends TestCase
{
    public function test_a_path_on_the_frontend_is_one(): void
    {
        foreach (['/', '/portal', '/admin/people/abc?find=x', '/a/b%5Cc'] as $url) {
            $this->assertTrue(LocalPath::is($url), $url);
            $this->assertSame($url, LocalPath::orHome($url));
        }
    }

    public function test_anything_that_could_lead_to_another_host_or_end_a_header_is_the_home_page(): void
    {
        foreach (['https://elsewhere.example/', '//elsewhere.example/', '/\\elsewhere.example', '/a\\b', 'portal', "/portal\r\nX: y", "/portal\tx", "/portal\x7f", "/portal\x00", ''] as $url) {
            $this->assertFalse(LocalPath::is($url), $url);
            $this->assertSame('/', LocalPath::orHome($url));
        }
    }
}
