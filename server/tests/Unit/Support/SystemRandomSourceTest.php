<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Support\SystemRandomSource;
use PHPUnit\Framework\TestCase;

/**
 * The system's random source gives bytes of the length asked and integers in their range.
 */
final class SystemRandomSourceTest extends TestCase
{
    public function test_bytes_are_the_length_asked_and_differ_each_time(): void
    {
        $random = new SystemRandomSource;

        $first = $random->bytes(32);
        $this->assertSame(32, strlen($first));
        $this->assertNotSame($first, $random->bytes(32));
    }

    public function test_an_integer_stays_in_its_range(): void
    {
        $random = new SystemRandomSource;
        for ($draw = 0; $draw < 50; $draw++) {
            $value = $random->integer(3, 5);
            $this->assertGreaterThanOrEqual(3, $value);
            $this->assertLessThanOrEqual(5, $value);
        }
    }

    public function test_an_empty_request_is_refused(): void
    {
        $this->expectException(\ValueError::class);

        (new SystemRandomSource)->bytes(0);
    }
}
