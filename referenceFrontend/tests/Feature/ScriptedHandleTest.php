<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\ApiClient\ApiTransport;
use App\Services\Api\BrowserHandle;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Cookie;
use Tests\Support\FakeApiTransport;
use Tests\Support\RoutedApiTransport;
use Tests\Support\ScriptedApi;
use Tests\Support\ScriptedApiTransport;
use Tests\TestCase;

/**
 * Each test transport, bound in place of the real one, gives the browser's handle a scripted answer
 * carries to the application's holder, so the frontend's whole layer writes it to `__Host-mhBrowser`
 * (docs/design.md API-16, SEC-18, D199), and sends the handle the cookie holds: what a feature test of
 * a sign-in screen shows.
 */
final class ScriptedHandleTest extends TestCase
{
    /** The operation the page calls. */
    private const string PATH = '/api/v1/health';

    /** The handle the browser's cookie holds. */
    private const string HANDLE = 'aBrowserHandleOfFortyLettersAndDigits123';

    /** The handle the answer gives. */
    private const string OTHER_HANDLE = 'anotherBrowserHandleOfFortyLettersAnd456';

    /** A health answer the contract gives. */
    private const array HEALTHY = ['etag' => '"rc388255cb082a8cfaf30a05055240a17"', 'status' => 'ok'];

    /**
     * Each transport, scripted with one answer that gives a handle, and how to read the handle its first
     * call sent.
     *
     * @return array<string, array{\Closure(): array{0: ApiTransport, 1: \Closure(): ?string}}>
     */
    public static function transports(): array
    {
        $headers = ['MH-Browser-Session' => self::OTHER_HANDLE];

        return [
            'ScriptedApi' => [static function () use ($headers): array {
                $transport = (new ScriptedApi)->respondWithHeaders('GET', self::PATH, 200, self::HEALTHY, $headers);

                return [$transport, static fn (): ?string => $transport->calls[0]['headers']['MH-Browser-Session'] ?? null];
            }],
            'ScriptedApiTransport' => [static function () use ($headers): array {
                $transport = (new ScriptedApiTransport)->respondWithHeaders('GET', self::PATH, 200, self::HEALTHY, $headers);

                return [$transport, static fn (): ?string => $transport->calls[0]['headers']['MH-Browser-Session'] ?? null];
            }],
            'RoutedApiTransport' => [static function () use ($headers): array {
                $transport = (new RoutedApiTransport)->respondWithHeaders('GET', self::PATH, 200, self::HEALTHY, $headers);

                return [$transport, static fn (): ?string => $transport->calls[0]['headers']['MH-Browser-Session'] ?? null];
            }],
            'FakeApiTransport' => [static function () use ($headers): array {
                $transport = new FakeApiTransport([[200, (string) json_encode(self::HEALTHY, JSON_THROW_ON_ERROR), $headers]]);

                return [$transport, static fn (): ?string => $transport->headers[0]['MH-Browser-Session'] ?? null];
            }],
        ];
    }

    /**
     * @param  \Closure(): array{0: ApiTransport, 1: \Closure(): ?string}  $script
     */
    #[DataProvider('transports')]
    public function test_the_handle_a_scripted_answer_gives_is_written_to_the_cookie(\Closure $script): void
    {
        [$transport, $sent] = $script();
        $this->app->instance(ApiTransport::class, $transport);

        $response = $this->withCookie(BrowserHandle::COOKIE, self::HANDLE)->post('/aFirstPartyCall');

        $response->assertOk();
        $this->assertSame(self::HANDLE, $sent());
        $cookie = $response->getCookie(BrowserHandle::COOKIE);
        $this->assertInstanceOf(Cookie::class, $cookie);
        $this->assertSame(self::OTHER_HANDLE, $cookie->getValue());
    }

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        Route::middleware('web')->post('/aFirstPartyCall', static function (): string {
            app(ApiTransport::class)->send('GET', self::PATH, [], null, [ApiTransport::FIRST_PARTY => '1']);

            return 'sent';
        });
    }
}
