<?php

declare(strict_types=1);

namespace Tests\Unit\Hooks;

use App\Enums\Catalogue\RefusalCode;
use App\Services\Hooks\CheckedOutboundHttp;
use App\Support\Hooks\OutboundHttpSettings;
use App\Support\Hooks\OutboundResponse;
use App\Support\Refusal;
use Illuminate\Http\Client\Factory;
use Tests\Support\Hooks\FixedHostResolver;
use Tests\Support\Hooks\TlsListener;
use Tests\Support\StaticSettings;
use Tests\TestCase;

/**
 * Calls out through the real cURL handler (docs/design.md SEC-65), against a listener of the test's own
 * on the loopback address: the host is named as an exception allowed to resolve to a private address, its
 * name resolves (for the checked call) to the loopback address and to nothing in the name system, so a
 * call that reaches the listener went to the address the check pinned. The listener's certificate is for
 * that host, issued by an authority the call is told to trust.
 */
final class CheckedOutboundHttpTransportTest extends TestCase
{
    private const string HOST = 'listener.test';

    /** @var array{authority: string, authorityKey: string, cert: string, key: string} */
    private static array $trusted;

    /** @var array{authority: string, authorityKey: string, cert: string, key: string} */
    private static array $untrusted;

    /** @var array{authority: string, authorityKey: string, cert: string, key: string} */
    private static array $otherHost;

    /** @var list<TlsListener> */
    private array $listeners = [];

    private StaticSettings $settings;

    #[\Override]
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::$trusted = TlsListener::issue(self::HOST);
        self::$untrusted = TlsListener::issue(self::HOST);
        // Issued by the trusted authority for another host: valid, but not for this name.
        self::$otherHost = TlsListener::issue('other.test', self::$trusted);
    }

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        // The one place a test sends a real request: to its own listener on the loopback, never past it,
        // so the base's refusal of a request no test faked is lifted here alone.
        $this->app->make(Factory::class)->allowStrayRequests();
        $this->settings = new StaticSettings([
            OutboundHttpSettings::TIMEOUT_SECONDS => 1,
            OutboundHttpSettings::MAX_BYTES => 2048,
            OutboundHttpSettings::PRIVATE_HOSTS => [self::HOST],
        ]);
    }

    #[\Override]
    protected function tearDown(): void
    {
        foreach ($this->listeners as $listener) {
            $listener->stop();
        }
        parent::tearDown();
    }

    public function test_a_call_reaches_the_pinned_address_with_the_body_and_headers_as_given(): void
    {
        $listener = $this->listen(self::$trusted, 'accept');

        $result = $this->http()->post($this->url($listener->port), '{"id":"x"}', ['Content-Type' => 'application/json', 'MH-Signature' => 'abc']);

        $this->assertEquals(new OutboundResponse(202), $result);
        $requests = $listener->requests();
        $this->assertCount(1, $requests);
        $this->assertSame('POST /hooks HTTP/1.1', $requests[0]['line']);
        $this->assertSame('{"id":"x"}', $requests[0]['body']);
        $this->assertSame('abc', $requests[0]['headers']['mh-signature'] ?? null);
        $this->assertSame(self::HOST.':'.$listener->port, $requests[0]['headers']['host'] ?? null, 'The host is the name, the connection the pinned address.');
    }

    public function test_a_closed_port_is_no_answer(): void
    {
        $result = $this->http()->post($this->url(TlsListener::closedPort()), '{}', ['Content-Type' => 'application/json']);

        $this->assertEquals(new OutboundResponse(null, 'noAnswer'), $result);
    }

    public function test_a_certificate_from_an_authority_not_trusted_is_refused(): void
    {
        $listener = $this->listen(self::$untrusted, 'accept');

        $result = $this->http()->post($this->url($listener->port), '{}', ['Content-Type' => 'application/json']);

        $this->assertEquals(new OutboundResponse(null, 'noAnswer'), $result);
        $this->assertSame([], $listener->requests(), 'Nothing is sent over a connection whose certificate failed.');
    }

    public function test_a_certificate_for_another_host_is_refused(): void
    {
        $listener = $this->listen(self::$otherHost, 'accept');

        $result = $this->http()->post($this->url($listener->port), '{}', ['Content-Type' => 'application/json']);

        $this->assertEquals(new OutboundResponse(null, 'noAnswer'), $result);
        $this->assertSame([], $listener->requests());
    }

    public function test_a_redirect_is_answered_as_it_is_and_not_followed(): void
    {
        $listener = $this->listen(self::$trusted, 'redirect');

        $result = $this->http()->post($this->url($listener->port), '{}', ['Content-Type' => 'application/json']);

        $this->assertInstanceOf(OutboundResponse::class, $result);
        $this->assertEquals(new OutboundResponse(302), $result);
        $this->assertFalse($result->succeeded());
        $this->assertCount(1, $listener->requests(), 'The redirect is not followed.');
    }

    public function test_an_answer_declared_past_the_size_limit_is_cut_off(): void
    {
        $listener = $this->listen(self::$trusted, 'large');

        $result = $this->http()->post($this->url($listener->port), '{}', ['Content-Type' => 'application/json']);

        $this->assertInstanceOf(OutboundResponse::class, $result);
        $this->assertSame('tooLarge', $result->failure);
        $this->assertFalse($result->succeeded());
    }

    public function test_an_error_answer_past_the_size_limit_is_cut_off_and_answered(): void
    {
        $listener = $this->listen(self::$trusted, 'largeError');

        $result = $this->http()->post($this->url($listener->port), '{}', ['Content-Type' => 'application/json']);

        $this->assertInstanceOf(OutboundResponse::class, $result);
        $this->assertSame('tooLarge', $result->failure);
    }

    public function test_an_answer_of_no_declared_length_past_the_size_limit_is_cut_off(): void
    {
        $listener = $this->listen(self::$trusted, 'largeUnsized');

        $result = $this->http()->post($this->url($listener->port), '{}', ['Content-Type' => 'application/json']);

        $this->assertInstanceOf(OutboundResponse::class, $result);
        $this->assertSame('tooLarge', $result->failure);
    }

    public function test_an_address_that_does_not_answer_in_time_is_given_up(): void
    {
        $listener = $this->listen(self::$trusted, 'silent');
        $started = hrtime(true);

        $result = $this->http()->post($this->url($listener->port), '{}', ['Content-Type' => 'application/json']);

        $this->assertEquals(new OutboundResponse(null, 'noAnswer'), $result);
        $this->assertLessThan(5.0, (hrtime(true) - $started) / 1e9, 'Given up at the time limit, one second.');
        $this->assertCount(1, $listener->requests(), 'The request was sent and no answer came.');
    }

    public function test_a_fetch_reaches_the_pinned_address_and_answers_with_the_body(): void
    {
        $listener = $this->listen(self::$trusted, 'body', '{"certificate":"x"}');

        $result = $this->http()->get($this->url($listener->port), ['Accept' => 'application/json']);

        $this->assertEquals(new OutboundResponse(200, null, '{"certificate":"x"}'), $result);
        $requests = $listener->requests();
        $this->assertCount(1, $requests);
        $this->assertSame('GET /hooks HTTP/1.1', $requests[0]['line']);
        $this->assertSame('application/json', $requests[0]['headers']['accept'] ?? null);
    }

    public function test_a_fetch_follows_no_redirect_and_carries_no_body_past_the_size_limit(): void
    {
        $redirect = $this->listen(self::$trusted, 'redirect');
        $large = $this->listen(self::$trusted, 'large');
        $untrusted = $this->listen(self::$untrusted, 'body', 'x');

        $redirected = $this->http()->get($this->url($redirect->port));
        $cut = $this->http()->get($this->url($large->port));
        $refused = $this->http()->get($this->url($untrusted->port));

        $this->assertInstanceOf(OutboundResponse::class, $redirected);
        $this->assertSame([302, null], [$redirected->status, $redirected->failure]);
        $this->assertCount(1, $redirect->requests(), 'The redirect is not followed.');
        $this->assertInstanceOf(OutboundResponse::class, $cut);
        $this->assertSame(['tooLarge', null], [$cut->failure, $cut->body], 'An answer past the limit carries no body.');
        $this->assertEquals(new OutboundResponse(null, 'noAnswer'), $refused);
    }

    public function test_a_fetch_of_an_address_that_fails_the_checks_is_refused_and_sent_nowhere(): void
    {
        $result = $this->http()->get('http://'.self::HOST.'/hooks');

        $this->assertInstanceOf(Refusal::class, $result);
        $this->assertSame(RefusalCode::AddressRefused, $result->code);
    }

    /**
     * Start a listener the test stops.
     *
     * @param  array{authority: string, authorityKey: string, cert: string, key: string}  $certificate  Its certificate.
     * @param  string  $mode  How it answers.
     * @param  string  $body  The body the `body` mode answers with.
     */
    private function listen(array $certificate, string $mode, string $body = ''): TlsListener
    {
        $listener = TlsListener::start($certificate, $mode, $body);
        $this->listeners[] = $listener;

        return $listener;
    }

    /**
     * The listener's address, by the host's name.
     *
     * @param  int  $port  The port.
     */
    private function url(int $port): string
    {
        return 'https://'.self::HOST.':'.$port.'/hooks';
    }

    /**
     * The call out under test: the real client, the host resolving to the loopback address, and the
     * test's own authority trusted.
     */
    private function http(): CheckedOutboundHttp
    {
        return new CheckedOutboundHttp($this->app->make(Factory::class), new FixedHostResolver([self::HOST => ['127.0.0.1']]), $this->settings, self::$trusted['authority']);
    }
}
