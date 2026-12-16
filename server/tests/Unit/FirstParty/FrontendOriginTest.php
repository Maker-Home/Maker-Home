<?php

declare(strict_types=1);

namespace Tests\Unit\FirstParty;

use App\Support\FirstParty\FrontendOrigin;
use PHPUnit\Framework\TestCase;

/**
 * A frontend's address in canonical form (docs/design.md API-17, SEC-54): the scheme and host in lower
 * case and a default port left out; a stated address is exactly an origin or nothing; and it matches a
 * return address by that address's origin.
 */
final class FrontendOriginTest extends TestCase
{
    public function test_a_stated_origin_is_written_in_canonical_form(): void
    {
        $this->assertSame('https://frontend.example.org', FrontendOrigin::ofStated('HTTPS://Frontend.Example.ORG:443')?->text());
        $this->assertSame('http://frontend.example.org', FrontendOrigin::ofStated('http://frontend.example.org:80')?->text());
        $this->assertSame('https://frontend.example.org:8443', FrontendOrigin::ofStated('https://frontend.example.org:8443')?->text());
        $this->assertSame('https://192.0.2.4:8191', FrontendOrigin::ofStated('https://192.0.2.4:8191')?->text());
    }

    public function test_anything_but_exactly_an_origin_is_none(): void
    {
        foreach (['', 'frontend.example.org', 'https://frontend.example.org/', 'https://frontend.example.org/sign-in', 'https://frontend.example.org?x=1',
            'https://someone@frontend.example.org', 'ftp://frontend.example.org', 'https://fr ontend.example.org', 'https://[2001:db8::1]'] as $stated) {
            $this->assertNull(FrontendOrigin::ofStated($stated), "'{$stated}' is not an origin.");
        }
    }

    public function test_it_is_the_origin_of_a_return_address_whatever_that_address_holds_beyond_it(): void
    {
        $origin = FrontendOrigin::ofStated('https://frontend.example.org');
        $this->assertNotNull($origin);

        $this->assertTrue($origin->isOriginOfOneOf(['https://other.example.org/sign-in/return', 'https://FRONTEND.example.org:443/sign-in/return?x=1']));
        $this->assertFalse($origin->isOriginOfOneOf(['https://frontend.example.org:8443/sign-in/return', 'http://frontend.example.org/sign-in/return', 'https://frontend.example.org.evil.example/sign-in/return']));
        $this->assertFalse($origin->isOriginOfOneOf([]));
    }

    public function test_an_address_that_names_a_user_or_a_password_has_no_origin(): void
    {
        $this->assertNull(FrontendOrigin::ofUrl('https://someone@frontend.example.org/sign-in/return'));
        $this->assertNull(FrontendOrigin::ofUrl('https://someone:secret@frontend.example.org/sign-in/return'));
        $this->assertFalse(FrontendOrigin::ofStated('https://frontend.example.org')?->isOriginOfOneOf(['https://someone@frontend.example.org/sign-in/return']), 'Where the passkeys\' reading refused a user, the one function does too.');
    }

    public function test_an_address_with_a_space_about_it_is_not_trimmed_into_an_origin(): void
    {
        $this->assertNull(FrontendOrigin::ofUrl(' https://frontend.example.org/'));
        $this->assertNull(FrontendOrigin::ofStated("https://frontend.example.org\n"));
    }

    public function test_a_host_of_other_characters_than_a_name_or_a_number_address_has_no_origin(): void
    {
        foreach (['https://[2001:db8::1]/signIn', 'https://front_end.example.org/signIn', 'https://fr%C3%B6nt.example.org/'] as $url) {
            $this->assertNull(FrontendOrigin::ofUrl($url), "'{$url}' has no origin this compares.");
        }
    }
}
