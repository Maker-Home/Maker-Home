<?php

declare(strict_types=1);

namespace Tests\Unit\RateLimits;

use App\Support\RateLimits\IpAddress;
use App\Support\RateLimits\IpRange;
use PHPUnit\Framework\TestCase;

/**
 * A block's range: an address or a CIDR range, kept by its network, holding the addresses in it and no
 * others (docs/design.md SEC-7).
 */
final class IpRangeTest extends TestCase
{
    public function test_a_range_is_kept_by_its_network_and_holds_the_addresses_in_it(): void
    {
        $range = IpRange::parse('203.0.113.77/24');

        $this->assertNotNull($range);
        $this->assertSame('203.0.113.0/24', $range->text());
        $this->assertTrue($range->contains($this->address('203.0.113.0')));
        $this->assertTrue($range->contains($this->address('203.0.113.255')));
        $this->assertFalse($range->contains($this->address('203.0.114.0')));
        $this->assertFalse($range->contains($this->address('2001:db8::1')));
    }

    public function test_a_single_address_is_a_range_of_one_written_without_its_length(): void
    {
        $this->assertSame('198.51.100.7', $this->range('198.51.100.7')->text());
        $this->assertSame('198.51.100.7', $this->range('198.51.100.7/32')->text());
        $this->assertSame('2001:db8::1', $this->range('2001:db8::1/128')->text());
        $this->assertFalse($this->range('198.51.100.7')->contains($this->address('198.51.100.8')));
    }

    public function test_an_ipv6_range_holds_the_addresses_under_its_prefix_even_off_a_byte_boundary(): void
    {
        $range = $this->range('2001:db8:abcd:12ff::/60');

        $this->assertSame('2001:db8:abcd:12f0::/60', $range->text());
        $this->assertTrue($range->contains($this->address('2001:db8:abcd:12f9::1')));
        $this->assertFalse($range->contains($this->address('2001:db8:abcd:1300::1')));
        $this->assertFalse($range->contains($this->address('203.0.113.9')));
    }

    public function test_the_whole_space_holds_every_address_of_its_family(): void
    {
        $this->assertTrue($this->range('0.0.0.0/0')->contains($this->address('203.0.113.9')));
        $this->assertTrue($this->range('::/0')->contains($this->address('2001:db8::1')));
    }

    public function test_an_ipv4_range_written_inside_ipv6_is_the_ipv4_range(): void
    {
        $this->assertSame('203.0.113.0/24', $this->range('::ffff:203.0.113.0/120')->text());
        $this->assertNull(IpRange::parse('::ffff:203.0.113.0/90'));
    }

    public function test_what_is_not_a_range_is_not_read(): void
    {
        foreach (['', '203.0.113.0/33', '2001:db8::/129', '203.0.113.0/', '203.0.113.0/024', '203.0.113.0/-1', '203.0.113.0/24/8', 'example.org/24'] as $text) {
            $this->assertNull(IpRange::parse($text), $text);
        }
    }

    /**
     * A range the test writes.
     *
     * @param  string  $text  The range.
     */
    private function range(string $text): IpRange
    {
        $range = IpRange::parse($text);
        $this->assertNotNull($range);

        return $range;
    }

    /**
     * An address the test writes.
     *
     * @param  string  $text  The address.
     */
    private function address(string $text): IpAddress
    {
        $address = IpAddress::parse($text);
        $this->assertNotNull($address);

        return $address;
    }
}
