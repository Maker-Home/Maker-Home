<?php

declare(strict_types=1);

namespace Tests\Unit\RateLimits;

use App\Support\RateLimits\IpAddress;
use PHPUnit\Framework\TestCase;

/**
 * An address has one canonical text however it arrives, and a limit counts an IPv6 address by its /64
 * (docs/design.md SEC-7, SEC-54).
 */
final class IpAddressTest extends TestCase
{
    public function test_an_ipv4_address_is_its_own_text_and_counted_as_itself(): void
    {
        $address = IpAddress::parse('203.0.113.9');

        $this->assertNotNull($address);
        $this->assertFalse($address->isIpv6());
        $this->assertSame('203.0.113.9', $address->text());
        $this->assertSame('203.0.113.9', $address->countedAs());
    }

    public function test_an_ipv6_address_is_written_compressed_and_counted_by_its_64(): void
    {
        $address = IpAddress::parse('2001:0DB8:0001:0002:abcd:0:0:1');

        $this->assertNotNull($address);
        $this->assertSame('2001:db8:1:2:abcd::1', $address->text());
        $this->assertSame('2001:db8:1:2::/64', $address->countedAs());
        $this->assertSame($address->countedAs(), IpAddress::parse('2001:db8:1:2:ffff:ffff:ffff:ffff')?->countedAs());
        $this->assertNotSame($address->countedAs(), IpAddress::parse('2001:db8:1:3::1')?->countedAs());
    }

    public function test_an_ipv4_address_written_inside_ipv6_is_the_ipv4_address(): void
    {
        $address = IpAddress::parse('::ffff:198.51.100.7');

        $this->assertNotNull($address);
        $this->assertSame('198.51.100.7', $address->text());
        $this->assertSame('198.51.100.7', $address->countedAs());
    }

    public function test_what_is_not_an_address_is_not_read(): void
    {
        foreach (['', 'unix:', 'localhost', '203.0.113.9:443', '203.0.113.9/32', '203.0.113.256', ' 203.0.113.9', '[2001:db8::1]', str_repeat('1', 46)] as $text) {
            $this->assertNull(IpAddress::parse($text), $text);
        }
    }
}
