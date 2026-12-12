<?php

declare(strict_types=1);

namespace Plugins\AffiniPay\Tests;

use App\Contracts\Capabilities\PluginFailure;
use App\Contracts\Capabilities\PluginTimedOut;
use Illuminate\Http\Client\Factory;
use PHPUnit\Framework\TestCase;
use Plugins\AffiniPay\GatewayApi;
use Tests\Support\Hooks\TlsListener;
use Tests\Support\MemoryLogger;

/**
 * The gateway's API over a real connection, to a listener of the test's own (docs/design.md SEC-65): a
 * call that writes is posted as JSON with the secret key as the HTTP Basic user and no password, a
 * redirect is answered as its status and not followed, an untrusted certificate is never spoken to, an
 * answer past the size limit is a failure, and a closed port is a time-out; a transfer that failed is
 * logged with its type and its cURL error number alone, so a certificate refused is told apart from a
 * port that is closed.
 */
final class GatewayApiTransportTest extends TestCase
{
    /** @var array{authority: string, authorityKey: string, cert: string, key: string} */
    private static array $trusted;

    /** @var array{authority: string, authorityKey: string, cert: string, key: string} */
    private static array $untrusted;

    /** @var list<TlsListener> */
    private array $listeners = [];

    /** The log the API under test writes to. */
    private MemoryLogger $log;

    /**
     * A fresh log.
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->log = new MemoryLogger;
    }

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

        $response = $this->api($listener)->post('/v1/charges', ['amount' => 2500, 'method' => 'tok_1aB2', 'source_id' => 'charge-1'], RecordedGateway::SECRET_KEY);

        $this->assertSame([200, 'txn_1aB2'], [$response->status, $response->record()['id'] ?? null]);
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

        $response = $this->api($listener)->get('/v1/merchant', [], RecordedGateway::SECRET_KEY);

        $this->assertSame(302, $response->status);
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
        } catch (PluginTimedOut $timedOut) {
            $this->assertStringNotContainsString(RecordedGateway::SECRET_KEY, $timedOut->getMessage());
        }
        $this->assertSame([], $listener->requests(), 'Nothing is sent over a connection whose certificate failed.');
    }

    /**
     * A failed transfer is logged with its type and its curl error alone, so a refused certificate is told from a closed port.
     */
    public function test_a_failed_transfer_is_logged_with_its_type_and_its_curl_error_alone_so_a_refused_certificate_is_told_from_a_closed_port(): void
    {
        $listener = $this->listen(self::$untrusted, 'body', '{"id":"merch_1aB2"}');
        $closed = 'https://localhost:'.TlsListener::closedPort();

        foreach (['https://localhost:'.$listener->port, $closed] as $url) {
            try {
                (new GatewayApi(new Factory, $this->log, $url, self::$trusted['authority']))->get('/v1/merchant', [], RecordedGateway::SECRET_KEY);
            } catch (PluginTimedOut) {
            }
        }

        $entries = $this->log->entries();
        $this->assertCount(2, $entries);
        $errors = [];
        foreach ($entries as $entry) {
            $this->assertSame(['warning', 'A transfer to the payment gateway failed'], [$entry['level'], $entry['message']]);
            $this->assertSame(['failure', 'curlError'], array_keys($entry['context']));
            $this->assertIsString($entry['context']['failure']);
            $this->assertIsInt($entry['context']['curlError']);
            $errors[] = $entry['context']['curlError'];
        }
        $this->assertNotSame($errors[0], $errors[1], 'A certificate that does not verify is not logged as a closed port is.');
        $this->assertSame(7, $errors[1], 'A closed port is cURL\'s failure to connect.');
        $logged = (string) json_encode($entries);
        foreach ([RecordedGateway::SECRET_KEY, 'localhost', (string) $listener->port] as $secret) {
            $this->assertStringNotContainsString($secret, $logged, 'Neither the key nor the address reaches the log.');
        }
    }

    /**
     * An answer larger than the limit is a failure.
     */
    public function test_an_answer_larger_than_the_limit_is_a_failure(): void
    {
        $listener = $this->listen(self::$trusted, 'large');

        $this->expectException(PluginFailure::class);

        (new GatewayApi(new Factory, $this->log, 'https://localhost:'.$listener->port, self::$trusted['authority'], 4096))->get('/v1/merchant', [], RecordedGateway::SECRET_KEY);
    }

    /**
     * A closed port is a time out.
     */
    public function test_a_closed_port_is_a_time_out(): void
    {
        $this->expectException(PluginTimedOut::class);

        (new GatewayApi(new Factory, $this->log, 'https://localhost:'.TlsListener::closedPort(), self::$trusted['authority']))->get('/v1/merchant', [], RecordedGateway::SECRET_KEY);
    }

    /**
     * A path that ends in a newline is never called.
     */
    public function test_a_path_that_ends_in_a_newline_is_never_called(): void
    {
        $this->expectException(\LogicException::class);

        (new GatewayApi(new Factory, $this->log, 'https://localhost:'.TlsListener::closedPort()))->get("/v1/events/evt_1aB2\n", [], RecordedGateway::SECRET_KEY);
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
        return new GatewayApi(new Factory, $this->log, 'https://localhost:'.$listener->port, self::$trusted['authority']);
    }
}
