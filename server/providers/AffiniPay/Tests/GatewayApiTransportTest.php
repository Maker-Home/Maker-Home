<?php

declare(strict_types=1);

namespace Providers\AffiniPay\Tests;

use App\Contracts\Capabilities\ProviderFailure;
use App\Contracts\Capabilities\ProviderTimedOut;
use Illuminate\Http\Client\Factory;
use PHPUnit\Framework\TestCase;
use Providers\AffiniPay\GatewayApi;
use Tests\Support\Hooks\TlsListener;

/**
 * The gateway's API over a real connection, to a listener of the test's own (docs/design.md SEC-65): a
 * call that writes is posted as JSON with the secret key as the HTTP Basic user and no password, a
 * redirect is answered as its status and not followed, an untrusted certificate is never spoken to, an
 * answer past the size limit is a failure, and a closed port is a time-out.
 */
final class GatewayApiTransportTest extends TestCase
{
    /** @var array{authority: string, authorityKey: string, cert: string, key: string} */
    private static array $trusted;

    /** @var array{authority: string, authorityKey: string, cert: string, key: string} */
    private static array $untrusted;

    /** @var list<TlsListener> */
    private array $listeners = [];

    /**
     * Make the certificates, one trusted and one not, for the run.
     */
    #[\Override]
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::$trusted = TlsListener::issue('localhost');
        self::$untrusted = TlsListener::issue('localhost');
    }

    /**
     * Stop every listener the test started.
     */
    #[\Override]
    protected function tearDown(): void
    {
        foreach ($this->listeners as $listener) {
            $listener->stop();
        }
        parent::tearDown();
    }

    /**
     * A call that writes is posted as json with the key as the user and its answer read.
     */
    public function test_a_call_that_writes_is_posted_as_json_with_the_key_as_the_user_and_its_answer_read(): void
    {
        $listener = $this->listen(self::$trusted, 'body', '{"id":"txn_1aB2","type":"CHARGE","status":"AUTHORIZED"}');

        $answer = $this->api($listener)->post('/v1/charges', ['amount' => 2500, 'method' => 'tok_1aB2', 'source_id' => 'charge-1'], RecordedGateway::SECRET_KEY);

        $this->assertSame([200, 'txn_1aB2'], [$answer->status, $answer->record()['id'] ?? null]);
        $requests = $listener->requests();
        $this->assertCount(1, $requests);
        $this->assertSame('POST /v1/charges HTTP/1.1', $requests[0]['line']);
        $this->assertSame('Basic '.base64_encode(RecordedGateway::SECRET_KEY.':'), $requests[0]['headers']['authorization'] ?? null);
        $this->assertSame(['amount' => 2500, 'method' => 'tok_1aB2', 'source_id' => 'charge-1'], json_decode($requests[0]['body'], true));
    }

    /**
     * A redirect is answered as its status and not followed.
     */
    public function test_a_redirect_is_answered_as_its_status_and_not_followed(): void
    {
        $listener = $this->listen(self::$trusted, 'redirect');

        $answer = $this->api($listener)->get('/v1/merchant', [], RecordedGateway::SECRET_KEY);

        $this->assertSame(302, $answer->status);
        $this->assertCount(1, $listener->requests(), 'The redirect is not followed.');
    }

    /**
     * A certificate from an authority not trusted is never spoken to.
     */
    public function test_a_certificate_from_an_authority_not_trusted_is_never_spoken_to(): void
    {
        $listener = $this->listen(self::$untrusted, 'body', '{"id":"merch_1aB2"}');

        try {
            $this->api($listener)->get('/v1/merchant', [], RecordedGateway::SECRET_KEY);
            $this->fail('A certificate that does not verify is no answer.');
        } catch (ProviderTimedOut $timedOut) {
            $this->assertStringNotContainsString(RecordedGateway::SECRET_KEY, $timedOut->getMessage());
        }
        $this->assertSame([], $listener->requests(), 'Nothing is sent over a connection whose certificate failed.');
    }

    /**
     * An answer larger than the limit is a failure.
     */
    public function test_an_answer_larger_than_the_limit_is_a_failure(): void
    {
        $listener = $this->listen(self::$trusted, 'large');

        $this->expectException(ProviderFailure::class);

        (new GatewayApi(new Factory, 'https://localhost:'.$listener->port, self::$trusted['authority'], 4096))->get('/v1/merchant', [], RecordedGateway::SECRET_KEY);
    }

    /**
     * A closed port is a time out.
     */
    public function test_a_closed_port_is_a_time_out(): void
    {
        $this->expectException(ProviderTimedOut::class);

        (new GatewayApi(new Factory, 'https://localhost:'.TlsListener::closedPort(), self::$trusted['authority']))->get('/v1/merchant', [], RecordedGateway::SECRET_KEY);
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
     * The API under test: the real client, at the listener's address, the test's own authority trusted.
     *
     * @param  TlsListener  $listener  The listener.
     */
    private function api(TlsListener $listener): GatewayApi
    {
        return new GatewayApi(new Factory, 'https://localhost:'.$listener->port, self::$trusted['authority']);
    }
}
