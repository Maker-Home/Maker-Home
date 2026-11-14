<?php

declare(strict_types=1);

namespace Tests\Unit\SecondFactor;

use App\Support\SecondFactor\PasskeyAddress;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The address a passkey ceremony is made for (docs/design.md SEC-2, R274): an origin in canonical form,
 * as the frontend's origin alone decides it, the first-party frontend's where the step kept one on the
 * request and otherwise the server's own, read from the request at each call.
 */
final class PasskeyAddressTest extends TestCase
{
    /**
     * Addresses and their canonical form.
     *
     * @return array<string, array{string, ?string}>
     */
    public static function addresses(): array
    {
        return [
            'already canonical' => ['https://front.example.org', 'https://front.example.org'],
            'case and a default port' => ['HTTPS://Front.Example.ORG:443', 'https://front.example.org'],
            'a path and a query' => ['https://front.example.org/signIn?x=1', 'https://front.example.org'],
            'a port of its own' => ['https://front.example.org:8443/', 'https://front.example.org:8443'],
            'plain http with its default port' => ['http://localhost:80', 'http://localhost'],
            'plain http on another port' => ['http://localhost:8090', 'http://localhost:8090'],
            'https on port 80' => ['https://front.example.org:80', 'https://front.example.org:80'],
            'a user' => ['https://someone@front.example.org', null],
            'another scheme' => ['ftp://front.example.org', null],
            'no host' => ['https:///signIn', null],
            'not an address' => ['front.example.org', null],
            'empty' => ['', null],
            'a space about it, which is never trimmed' => [' https://front.example.org ', null],
            'a host of other characters than a name or a number address' => ['https://[2001:db8::1]', null],
        ];
    }

    #[DataProvider('addresses')]
    public function test_an_address_is_made_canonical_or_refused(string $address, ?string $canonical): void
    {
        $passkeys = new PasskeyAddress(static fn (): Request => Request::create('/'), static fn (): string => $address);
        if ($canonical === null) {
            $this->expectException(\LogicException::class);
        }

        $this->assertSame($canonical, $passkeys->serverOrigin());
    }

    public function test_a_kept_frontend_address_is_exactly_an_origin_where_the_servers_may_have_a_path(): void
    {
        $request = Request::create('https://server.example.org/api/v1/x');
        $request->attributes->set(PasskeyAddress::FIRST_PARTY_ORIGIN, 'https://front.example.org/signIn');
        $address = new PasskeyAddress(static fn (): Request => $request, static fn (): string => 'https://server.example.org/signIn');

        $this->assertSame('https://server.example.org', $address->serverOrigin());
        $this->expectException(\LogicException::class);
        $address->origin();
    }

    public function test_the_address_is_the_servers_own_unless_the_step_kept_the_frontends_on_the_request(): void
    {
        $request = Request::create('https://server.example.org/signIn');
        $address = new PasskeyAddress(static fn (): Request => $request, static fn (): string => 'https://Server.Example.org/');

        $this->assertSame('https://server.example.org', $address->origin());
        $this->assertSame('server.example.org', $address->relyingPartyId());

        $request->attributes->set(PasskeyAddress::FIRST_PARTY_ORIGIN, 'https://front.example.org:8443');

        $this->assertSame('https://front.example.org:8443', $address->origin(), 'Read again at each call.');
        $this->assertSame('front.example.org', $address->relyingPartyId());
        $this->assertSame('https://server.example.org', $address->serverOrigin());
    }

    public function test_the_request_in_hand_is_asked_at_each_call(): void
    {
        $requests = [Request::create('https://server.example.org/api/v1/x'), Request::create('https://server.example.org/signIn')];
        $requests[0]->attributes->set(PasskeyAddress::FIRST_PARTY_ORIGIN, 'https://front.example.org');
        $address = new PasskeyAddress(static function () use (&$requests): Request {
            return array_shift($requests) ?? throw new \LogicException('Asked once a call.');
        }, static fn (): string => 'https://server.example.org');

        $this->assertSame('https://front.example.org', $address->origin());
        $this->assertSame('https://server.example.org', $address->origin(), 'The next request is the server\'s pages\'.');
    }

    public function test_a_kept_value_that_is_not_an_origin_is_a_fault(): void
    {
        $request = Request::create('https://server.example.org/api/v1/x');
        $request->attributes->set(PasskeyAddress::FIRST_PARTY_ORIGIN, ['https://front.example.org']);
        $address = new PasskeyAddress(static fn (): Request => $request, static fn (): string => 'https://server.example.org');

        $this->expectException(\LogicException::class);
        $address->origin();
    }

    public function test_a_server_address_that_is_not_an_origin_is_a_fault(): void
    {
        $address = new PasskeyAddress(static fn (): Request => Request::create('/'), static fn (): string => 'server.example.org');

        $this->expectException(\LogicException::class);
        $address->origin();
    }
}
