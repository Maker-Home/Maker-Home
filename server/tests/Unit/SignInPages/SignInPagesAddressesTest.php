<?php

declare(strict_types=1);

namespace Tests\Unit\SignInPages;

use App\Support\SignInPages\SignInPagesAddresses;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Where a link lands (docs/design.md SEC-20, SEC-32, R271): on the server's pages when it is given no
 * landing, and otherwise at a path of a frontend's own joined to its origin, with the same secret in the
 * same query field.
 */
final class SignInPagesAddressesTest extends TestCase
{
    private const string SECRET = 'AbCdEfGhIjKlMnOpQrStUvWxYz0123456789-_AbCdE';

    public function test_a_link_with_no_landing_is_the_servers_own(): void
    {
        $link = (new SignInPagesAddresses('https://server.example.org/'))->link(self::SECRET);

        $this->assertSame('https://server.example.org/signIn/links?secret='.self::SECRET, $link);
        $this->assertSame($link, SignInPagesAddresses::landedAt($link, null));
    }

    public function test_a_link_landing_on_a_frontend_carries_the_same_secret_there(): void
    {
        $link = (new SignInPagesAddresses('https://server.example.org'))->link(self::SECRET);
        $landing = SignInPagesAddresses::frontendLanding('https://frontend.example.org:8443', SignInPagesAddresses::FRONTEND_LINK);

        $this->assertSame('https://frontend.example.org:8443/signIn/link', $landing);
        $this->assertSame('https://frontend.example.org:8443/signIn/link?secret='.self::SECRET, SignInPagesAddresses::landedAt($link, $landing));
        $this->assertSame('https://frontend.example.org/confirm/link', SignInPagesAddresses::frontendLanding('https://frontend.example.org', SignInPagesAddresses::FRONTEND_REAUTHENTICATION_LINK));
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function notLandings(): array
    {
        return [
            'an origin with a path' => ['https://frontend.example.org/somewhere', SignInPagesAddresses::FRONTEND_LINK],
            'an origin with a query' => ['https://frontend.example.org?next=1', SignInPagesAddresses::FRONTEND_LINK],
            'an origin with a person in it' => ['https://someone@frontend.example.org', SignInPagesAddresses::FRONTEND_LINK],
            'no scheme' => ['frontend.example.org', SignInPagesAddresses::FRONTEND_LINK],
            'another scheme' => ['ftp://frontend.example.org', SignInPagesAddresses::FRONTEND_LINK],
            'a path the frontend has no link page at' => ['https://frontend.example.org', '/signIn/elsewhere'],
        ];
    }

    #[DataProvider('notLandings')]
    public function test_a_landing_is_only_an_origin_and_one_of_the_two_paths(string $origin, string $path): void
    {
        $this->expectException(\InvalidArgumentException::class);

        SignInPagesAddresses::frontendLanding($origin, $path);
    }

    public function test_a_link_with_no_secret_or_a_landing_with_a_query_of_its_own_is_refused(): void
    {
        $refused = 0;
        foreach ([['https://server.example.org/signIn/links', 'https://frontend.example.org/signIn/link'], ['https://server.example.org/signIn/links?secret='.self::SECRET, 'https://frontend.example.org/signIn/link?more=1']] as [$link, $landsAt]) {
            try {
                SignInPagesAddresses::landedAt($link, $landsAt);
            } catch (\InvalidArgumentException) {
                $refused++;
            }
        }

        $this->assertSame(2, $refused);
    }
}
