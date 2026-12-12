<?php

declare(strict_types=1);

namespace Tests\Unit\Production;

use App\Http\Middleware\SecureOnConnector;
use App\Support\RateLimits\RateLimitSettings;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\StaticSettings;

/**
 * Through the front a browser may reach the connector over plain HTTP, and the connector reaches PHP over
 * a socket with no TLS either way (docs/design.md SEC-18, SEC-55): only a request the front states came
 * over HTTPS is taken for one, by the header the setting names, and any other is sent to the https
 * address before anything of it is served.
 */
final class SecureOnConnectorTest extends TestCase
{
    public function test_a_request_the_front_states_came_over_plain_http_is_sent_to_the_https_address_and_not_served(): void
    {
        $served = false;
        $request = self::onConnector('POST', 'http://server.example.org/signIn/password?next=%2Fhome', ['HTTP_X_FORWARDED_PROTO' => 'http']);

        $response = self::middleware()->handle($request, static function () use (&$served): Response {
            $served = true;

            return new Response('page');
        });

        $this->assertFalse($served, 'Nothing of a plain request is served or taken.');
        $this->assertSame(308, $response->getStatusCode(), 'The redirect keeps the method.');
        $this->assertSame('https://server.example.org/signIn/password?next=%2Fhome', $response->headers->get('Location'));
    }

    public function test_a_request_whose_scheme_the_front_does_not_state_is_sent_to_the_https_address(): void
    {
        $response = self::middleware()->handle(self::onConnector('GET', 'http://server.example.org/signIn', []), static fn (): Response => new Response('page'));

        $this->assertSame(308, $response->getStatusCode());
        $this->assertSame('https://server.example.org/signIn', $response->headers->get('Location'));
    }

    public function test_a_request_the_front_states_came_over_https_is_marked_secure(): void
    {
        $request = self::onConnector('GET', 'http://server.example.org/signIn', ['HTTP_X_FORWARDED_PROTO' => 'HTTPS']);

        $response = self::middleware()->handle($request, static fn (Request $passed): Response => new Response($passed->isSecure() ? 'secure' : 'plain'));

        $this->assertSame('secure', $response->getContent());
    }

    public function test_the_scheme_is_read_from_the_header_the_setting_names_and_no_other(): void
    {
        $middleware = self::middleware('CF-Visitor-Scheme');

        $other = $middleware->handle(self::onConnector('GET', 'http://server.example.org/', ['HTTP_X_FORWARDED_PROTO' => 'https']), static fn (): Response => new Response('page'));
        $named = $middleware->handle(self::onConnector('GET', 'http://server.example.org/', ['HTTP_CF_VISITOR_SCHEME' => 'https']), static fn (): Response => new Response('page'));

        $this->assertSame(308, $other->getStatusCode(), 'A header the setting does not name is not believed.');
        $this->assertSame('page', $named->getContent());
    }

    public function test_on_any_other_listener_the_request_says_itself_whether_it_is_secure(): void
    {
        $request = Request::create('http://server.example.org/signIn', 'GET', [], [], [], ['MH_LISTENER' => 'direct', 'HTTP_X_FORWARDED_PROTO' => 'https']);

        $response = self::middleware()->handle($request, static fn (Request $passed): Response => new Response($passed->isSecure() ? 'secure' : 'plain'));

        $this->assertSame('plain', $response->getContent(), 'Served as it came, and no header makes it secure.');
    }

    public function test_the_setting_must_name_a_header(): void
    {
        $check = RateLimitSettings::frontSchemeHeaderCheck();

        $this->assertNull($check(RateLimitSettings::DEFAULT_FRONT_SCHEME_HEADER));
        $this->assertNotNull($check(''), 'Without a header no request through the front could be told to be secure.');
        $this->assertNotNull($check("X-Proto\r\nX-Other"));
        $this->assertNotNull($check(1));
    }

    /**
     * The middleware, with the front's scheme header set.
     *
     * @param  string  $header  The header's name.
     */
    private static function middleware(string $header = RateLimitSettings::DEFAULT_FRONT_SCHEME_HEADER): SecureOnConnector
    {
        return new SecureOnConnector(new StaticSettings([RateLimitSettings::FRONT_SCHEME_HEADER => $header]));
    }

    /**
     * A request as the web server hands it to PHP from the connector's listener.
     *
     * @param  string  $method  The method.
     * @param  string  $url  The address, as PHP sees it over the socket.
     * @param  array<string, string>  $server  The headers and server values sent beside it.
     */
    private static function onConnector(string $method, string $url, array $server): Request
    {
        return Request::create($url, $method, [], [], [], ['MH_LISTENER' => 'connector', 'REMOTE_ADDR' => 'unix:', ...$server]);
    }
}
