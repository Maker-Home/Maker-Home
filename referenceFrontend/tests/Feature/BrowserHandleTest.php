<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\ApiClient\ApiTransport;
use App\Services\Api\BrowserHandle;
use App\Services\Api\HttpApiTransport;
use App\Support\FrontendWiring;
use Illuminate\Http\Client\Request as SentRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\Cookie;
use Tests\TestCase;

/**
 * The browser's handle through the frontend's whole layer (docs/design.md API-16, SEC-18, D199): read
 * from its cookie, sent on a first-party call, replaced by the one an answer gives, and written back to
 * `__Host-mhBrowser` with the attributes SEC-18 asks, and no cookie of its own on any other answer.
 */
final class BrowserHandleTest extends TestCase
{
    /** A handle as the server gives one. */
    private const string HANDLE = 'aBrowserHandleOfFortyLettersAndDigits123';

    /** Another handle as the server gives one. */
    private const string OTHER_HANDLE = 'anotherBrowserHandleOfFortyLettersAnd456';

    public function test_a_handle_an_answer_gives_is_written_to_its_cookie_with_the_attributes_sec18_asks(): void
    {
        Http::fake(['*' => Http::response(['state' => 'signedIn'], 200, ['MH-Browser-Session' => self::OTHER_HANDLE])]);
        $this->travelTo('2030-01-01 00:00:00');

        $response = $this->withCookie(BrowserHandle::COOKIE, self::HANDLE)->post('/aFirstPartyCall');

        $response->assertOk();
        Http::assertSent(static fn (SentRequest $sent): bool => $sent->header('MH-Browser-Session') === [self::HANDLE]);
        $cookie = $response->getCookie(BrowserHandle::COOKIE, false);
        $this->assertInstanceOf(Cookie::class, $cookie);
        $this->assertTrue($cookie->isSecure());
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertSame(Cookie::SAMESITE_LAX, $cookie->getSameSite());
        $this->assertSame('/', $cookie->getPath());
        $this->assertNull($cookie->getDomain());
        $this->assertSame(strtotime('2031-01-01 00:00:00 UTC'), $cookie->getExpiresTime());
        $this->assertNotSame(self::OTHER_HANDLE, $cookie->getValue(), 'The cookie is encrypted.');
        $decrypted = $response->getCookie(BrowserHandle::COOKIE);
        $this->assertInstanceOf(Cookie::class, $decrypted);
        $this->assertSame(self::OTHER_HANDLE, $decrypted->getValue());
    }

    public function test_the_handle_the_cookie_holds_is_sent_and_no_cookie_is_written_when_the_answer_gives_the_same(): void
    {
        Http::fake(['*' => Http::response(['state' => 'signedIn'], 200, ['MH-Browser-Session' => self::HANDLE])]);

        $response = $this->withCookie(BrowserHandle::COOKIE, self::HANDLE)->post('/aFirstPartyCall');

        $response->assertOk();
        Http::assertSent(static fn (SentRequest $sent): bool => $sent->header('MH-Browser-Session') === [self::HANDLE]);
        $this->assertNull($response->getCookie(BrowserHandle::COOKIE, false));
        self::assertTheOneCookieNamesASession($response);
    }

    public function test_a_call_that_is_not_first_party_sends_no_handle_and_writes_none(): void
    {
        Http::fake(['*' => Http::response(['etag' => '"r3a9c1e5b7d2f4a6c8e0b1d3f5a7c9e2b"', 'status' => 'ok', 'checks' => []], 200, ['MH-Browser-Session' => self::OTHER_HANDLE])]);

        $response = $this->withCookie(BrowserHandle::COOKIE, self::HANDLE)->post('/anOtherCall');

        $response->assertOk();
        Http::assertSent(static fn (SentRequest $sent): bool => ! $sent->hasHeader('MH-Browser-Session') && ! $sent->hasHeader('MH-Frontend-Origin'));
        self::assertTheOneCookieNamesASession($response);
    }

    public function test_a_cookie_that_does_not_decrypt_is_no_handle(): void
    {
        Http::fake(['*' => Http::response(['state' => 'signedIn'])]);

        $this->withUnencryptedCookie(BrowserHandle::COOKIE, self::HANDLE)->post('/aFirstPartyCall')->assertOk();

        Http::assertSent(static fn (SentRequest $sent): bool => ! $sent->hasHeader('MH-Browser-Session'));
    }

    public function test_a_forgotten_handle_takes_the_cookie_away(): void
    {
        $response = $this->withCookie(BrowserHandle::COOKIE, self::HANDLE)->post('/aForgottenHandle');

        $response->assertOk();
        $cookie = $response->getCookie(BrowserHandle::COOKIE, false);
        $this->assertInstanceOf(Cookie::class, $cookie);
        $this->assertTrue($cookie->isCleared());
        $this->assertTrue($cookie->isSecure());
    }

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(FrontendWiring::class, new FrontendWiring('https://api.mh.test', 'mhk_testFront_secret', 'client', 'secret', 'https://source.mh.test', '', '', 'https://localhost'));
        Route::middleware('web')->post('/aFirstPartyCall', static function (): string {
            app(ApiTransport::class)->send('POST', '/api/v1/frontendSignIns/passwords', [], [], [HttpApiTransport::FIRST_PARTY_MARKER => '1', HttpApiTransport::KEY_ONLY_MARKER => '1']);

            return 'sent';
        });
        Route::middleware('web')->post('/anOtherCall', static function (): string {
            app(ApiTransport::class)->send('GET', '/api/v1/health', [], null, []);

            return 'sent';
        });
        Route::middleware('web')->post('/aForgottenHandle', static function (): string {
            app(BrowserHandle::class)->forget();

            return 'forgotten';
        });
    }
}
