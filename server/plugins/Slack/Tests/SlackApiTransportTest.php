<?php

declare(strict_types=1);

namespace Plugins\Slack\Tests;

use App\Contracts\Capabilities\PluginTimedOut;
use App\Support\Refusal;
use Illuminate\Http\Client\Factory;
use PHPUnit\Framework\TestCase;
use Plugins\Slack\SlackApi;
use Tests\Support\Hooks\TlsListener;

/**
 * Slack's Web API through Laravel's real HTTP client and its library's real handler (docs/design.md
 * SEC-65, SLK-7), against a listener of the test's own on the loopback address, whose certificate is for
 * `localhost` and issued by an authority the call is told to trust: the options every call is made with
 * are the ones the library takes, a whole answer is read, a redirect is not followed and an untrusted
 * certificate is never spoken to.
 */
final class SlackApiTransportTest extends TestCase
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
     * A method that writes is posted as json with the token and its answer read.
     */
    public function test_a_method_that_writes_is_posted_as_json_with_the_token_and_its_answer_read(): void
    {
        $listener = $this->listen(self::$trusted, 'body', '{"ok":true,"channel":"D0123ABCDE","ts":"1800000000.000100"}');

        $answer = $this->api($listener)->write('chat.postMessage', ['channel' => 'U0123ABCDE', 'text' => 'Hello', 'mrkdwn' => false], RecordedSlack::TOKEN);

        $this->assertSame(['ok' => true, 'channel' => 'D0123ABCDE', 'ts' => '1800000000.000100'], $answer);
        $requests = $listener->requests();
        $this->assertCount(1, $requests);
        $this->assertSame('POST /api/chat.postMessage HTTP/1.1', $requests[0]['line']);
        $this->assertSame('Bearer '.RecordedSlack::TOKEN, $requests[0]['headers']['authorization'] ?? null);
        $this->assertSame('application/json; charset=utf-8', $requests[0]['headers']['content-type'] ?? null, 'Slack warns of JSON that does not name its character set.');
        $this->assertSame(['channel' => 'U0123ABCDE', 'text' => 'Hello', 'mrkdwn' => false], json_decode($requests[0]['body'], true));
    }

    /**
     * A method that reads is posted as a form.
     */
    public function test_a_method_that_reads_is_posted_as_a_form(): void
    {
        $listener = $this->listen(self::$trusted, 'body', '{"ok":false,"error":"users_not_found"}');

        $answer = $this->api($listener)->read('users.lookupByEmail', ['email' => 'member@example.org'], RecordedSlack::TOKEN);

        $this->assertSame(['ok' => false, 'error' => 'users_not_found'], $answer);
        $this->assertSame('email=member%40example.org', $listener->requests()[0]['body']);
    }

    /**
     * A redirect is answered as its status and not followed.
     */
    public function test_a_redirect_is_answered_as_its_status_and_not_followed(): void
    {
        $listener = $this->listen(self::$trusted, 'redirect');

        $answer = $this->api($listener)->read('auth.test', [], RecordedSlack::TOKEN);

        $this->assertInstanceOf(Refusal::class, $answer);
        $this->assertStringContainsString('status 302', $answer->message);
        $this->assertCount(1, $listener->requests(), 'The redirect is not followed.');
    }

    /**
     * A certificate from an authority not trusted is never spoken to.
     */
    public function test_a_certificate_from_an_authority_not_trusted_is_never_spoken_to(): void
    {
        $listener = $this->listen(self::$untrusted, 'body', '{"ok":true}');

        try {
            $this->api($listener)->read('auth.test', [], RecordedSlack::TOKEN);
            $this->fail('A certificate that does not verify is no answer.');
        } catch (PluginTimedOut $timedOut) {
            $this->assertStringNotContainsString(RecordedSlack::TOKEN, $timedOut->getMessage());
        }
        $this->assertSame([], $listener->requests(), 'Nothing is sent over a connection whose certificate failed.');
    }

    /**
     * A closed port is a time out.
     */
    public function test_a_closed_port_is_a_time_out(): void
    {
        $this->expectException(PluginTimedOut::class);

        (new SlackApi(new Factory, 'https://localhost:'.TlsListener::closedPort().'/api/', self::$trusted['authority']))->read('auth.test', [], RecordedSlack::TOKEN);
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
     * The Web API under test: the real client, at the listener's address, the test's own authority trusted.
     *
     * @param  TlsListener  $listener  The listener.
     */
    private function api(TlsListener $listener): SlackApi
    {
        return new SlackApi(new Factory, 'https://localhost:'.$listener->port.'/api/', self::$trusted['authority']);
    }
}
