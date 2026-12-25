<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Api;

use App\Enums\AddressVoucher;
use App\Support\Api\AddressDetails;
use App\Support\Api\IpAddress;
use App\Support\Api\MalformedAddress;
use PHPUnit\Framework\TestCase;

/**
 * Network addresses: written in canonical text, what is not one not read, the caller's address the stated one where
 * there is one, a Unix socket never stated, and a malformed one naming its header and the API's code (SEC-54).
 */
final class AddressesTest extends TestCase
{
    public function test_an_address_is_written_in_its_canonical_text(): void
    {
        $this->assertSame('203.0.113.9', IpAddress::parse('203.0.113.9')?->text());
        $this->assertSame('2001:db8::a', IpAddress::parse('2001:DB8:0:0:0:0:0:A')?->text());
        $this->assertSame('203.0.113.9', IpAddress::parse('::ffff:203.0.113.9')?->text());
    }

    public function test_what_is_not_one_address_is_not_read(): void
    {
        foreach (['', 'unix:', '203.0.113.9:443', '203.0.113.9, 198.51.100.7', '2001:db8::/64', 'not an address', str_repeat('1', 46)] as $text) {
            $this->assertNull(IpAddress::parse($text), $text);
        }
    }

    public function test_the_callers_address_is_the_stated_one_when_there_is_one(): void
    {
        $details = new AddressDetails('unix:', '203.0.113.9', AddressVoucher::Front);

        $this->assertSame('203.0.113.9', $details->callerAddress());
        $this->assertSame('203.0.113.9', $details->addressToState());
    }

    public function test_a_connection_with_nothing_stated_speaks_for_itself(): void
    {
        $details = new AddressDetails('198.51.100.7');

        $this->assertNull($details->statedAddress);
        $this->assertSame(AddressVoucher::None, $details->vouchedBy);
        $this->assertSame('198.51.100.7', $details->addressToState());
    }

    public function test_a_unix_socket_is_never_stated_as_an_address(): void
    {
        $this->assertSame('unix:', (new AddressDetails('unix:'))->callerAddress());
        $this->assertNull((new AddressDetails('unix:'))->addressToState());
    }

    public function test_a_malformed_address_names_its_header_and_the_apis_code(): void
    {
        $this->assertSame('X-Front', (new MalformedAddress('X-Front'))->headerName);
        $this->assertSame('invalidArgument', MalformedAddress::CODE);
    }
}
