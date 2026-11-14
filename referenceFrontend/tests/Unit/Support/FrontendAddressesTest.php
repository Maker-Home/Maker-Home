<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Support\FrontendWiring;
use PHPUnit\Framework\TestCase;

/**
 * The frontend's own addresses, MH_FRONTEND_ADDRESSES, and the one it states for a request (API-17).
 */
final class FrontendAddressesTest extends TestCase
{
    public function test_the_addresses_are_read_from_the_configuration_in_canonical_form(): void
    {
        $wiring = FrontendWiring::fromConfiguration(['frontend_addresses' => ' HTTPS://Members.Example.org:443/ , http://frontend.localhost:80,https://frontend.localhost:8191, https://members.example.org']);

        $this->assertSame(['https://members.example.org', 'http://frontend.localhost', 'https://frontend.localhost:8191'], $wiring->frontendAddresses());
    }

    public function test_the_address_the_browser_used_is_stated_where_it_is_on_the_list(): void
    {
        $wiring = self::wiring('https://members.example.org,https://frontend.localhost:8191');

        $this->assertSame('https://frontend.localhost:8191', $wiring->addressToState('https://Frontend.Localhost:8191'));
        $this->assertSame('https://members.example.org', $wiring->addressToState('https://members.example.org:443'));
    }

    public function test_an_address_the_browser_used_that_is_not_on_the_list_states_the_first(): void
    {
        $wiring = self::wiring('https://members.example.org,https://frontend.localhost:8191');

        $this->assertSame('https://members.example.org', $wiring->addressToState('https://attacker.example'));
        $this->assertSame('https://members.example.org', $wiring->addressToState('http://frontend.localhost:8191'));
        $this->assertSame('https://members.example.org', $wiring->addressToState('not an address'));
    }

    public function test_no_addresses_set_stops_loudly_naming_the_variable(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('MH_FRONTEND_ADDRESSES is not set');

        self::wiring('  ')->frontendAddresses();
    }

    public function test_an_entry_that_is_not_the_address_of_a_site_stops_loudly(): void
    {
        foreach (['https://members.example.org/signIn', 'ftp://members.example.org', 'members.example.org', 'https://user:pass@members.example.org', 'https://members.example.org?a=1', 'https://members.example.org,'] as $listed) {
            try {
                self::wiring($listed)->frontendAddresses();
                $this->fail("{$listed} is refused.");
            } catch (\RuntimeException $refused) {
                $this->assertStringContainsString('MH_FRONTEND_ADDRESSES holds something that is not the address of a site', $refused->getMessage());
            }
        }
    }

    /**
     * The wiring with these addresses of the frontend's own.
     *
     * @param  string  $addresses  As MH_FRONTEND_ADDRESSES lists them.
     */
    private static function wiring(string $addresses): FrontendWiring
    {
        return new FrontendWiring('https://api.example', 'https://signin.example', 'mhk_front_secret', 'client', 'secret', 'https://source.example', '', '', $addresses);
    }
}
