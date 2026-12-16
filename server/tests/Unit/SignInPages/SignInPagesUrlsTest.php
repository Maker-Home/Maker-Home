<?php

declare(strict_types=1);

namespace Tests\Unit\SignInPages;

use App\Support\SignInPages\SignInPagesUrls;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Where a link lands (docs/design.md SEC-20, SEC-32, R271): on the server's pages when it is given no
 * landing, and otherwise at a path of a frontend's own joined to its origin, with the same secret in the
 * same query field.
 */
final class SignInPagesUrlsTest extends TestCase
{
    private const string SECRET = 'AbCdEfGhIjKlMnOpQrStUvWxYz0123456789-_AbCdE';

    public function test_a_link_with_no_landing_is_the_servers_own(): void
    {
        $link = (new SignInPagesUrls('https://server.example.org/'))->link(self::SECRET);

        $this->assertSame('https://server.example.org/signIn/links?secret='.self::SECRET, $link);
        $this->assertSame($link, SignInPagesUrls::landedAt($link, null));
    }

    public function test_a_link_landing_on_a_frontend_carries_the_same_secret_there(): void
    {
        $link = (new SignInPagesUrls('https://server.example.org'))->link(self::SECRET);
        $landing = SignInPagesUrls::frontendLanding('https://frontend.example.org:8443', SignInPagesUrls::FRONTEND_LINK);

        $this->assertSame('https://frontend.example.org:8443/sign-in/link', $landing);
        $this->assertSame('https://frontend.example.org:8443/sign-in/link?secret='.self::SECRET, SignInPagesUrls::landedAt($link, $landing));
        $this->assertSame('https://frontend.example.org/confirm/link', SignInPagesUrls::frontendLanding('https://frontend.example.org', SignInPagesUrls::FRONTEND_REAUTHENTICATION_LINK));
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function notLandings(): array
    {
        return [
            'an origin with a path' => ['https://frontend.example.org/somewhere', SignInPagesUrls::FRONTEND_LINK],
            'an origin with a query' => ['https://frontend.example.org?next=1', SignInPagesUrls::FRONTEND_LINK],
            'an origin with a person in it' => ['https://someone@frontend.example.org', SignInPagesUrls::FRONTEND_LINK],
            'no scheme' => ['frontend.example.org', SignInPagesUrls::FRONTEND_LINK],
            'another scheme' => ['ftp://frontend.example.org', SignInPagesUrls::FRONTEND_LINK],
            'a path the frontend has no link page at' => ['https://frontend.example.org', '/signIn/elsewhere'],
        ];
    }

    #[DataProvider('notLandings')]
    public function test_a_landing_is_only_an_origin_and_one_of_the_two_paths(string $origin, string $path): void
    {
        $this->expectException(\InvalidArgumentException::class);

        SignInPagesUrls::frontendLanding($origin, $path);
    }

    public function test_a_link_with_no_secret_or_a_landing_with_a_query_of_its_own_is_refused(): void
    {
        $refused = 0;
        foreach ([['https://server.example.org/signIn/links', 'https://frontend.example.org/sign-in/link'], ['https://server.example.org/signIn/links?secret='.self::SECRET, 'https://frontend.example.org/sign-in/link?more=1']] as [$link, $landsAt]) {
            try {
                SignInPagesUrls::landedAt($link, $landsAt);
            } catch (\InvalidArgumentException) {
                $refused++;
            }
        }

        $this->assertSame(2, $refused);
    }
}
