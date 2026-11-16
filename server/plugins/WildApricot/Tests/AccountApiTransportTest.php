<?php

declare(strict_types=1);

namespace Plugins\WildApricot\Tests;

use App\Contracts\Capabilities\PluginFailure;
use App\Support\Integrations\IntegrationSettings;
use App\Support\Refusal;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use PHPUnit\Framework\TestCase;
use Plugins\WildApricot\AccountApi;
use Tests\Support\Hooks\TlsListener;

/**
 * The account's API through Laravel's real HTTP client and its library's real curl handler (docs/design.md
 * SEC-65, MIG-2), against a listener of the test's own on the loopback address, whose certificate is for
 * `localhost` and issued by an authority the call is told to trust: the options every call is made with
 * are ones the library takes, a token and the contacts are read, a redirect is not followed, an answer
 * past the size limit is the plugin's own fault, and an untrusted certificate is never spoken to.
 */
final class AccountApiTransportTest extends TestCase
{
    /** The listener's one answer, which holds a token, a list of ids and a page of contacts at once. */
    private const string ANSWER = '{"access_token":"transport-token","expires_in":1800,"Permissions":[{"AccountId":7}],"ContactIdentifiers":[3,4],"Contacts":[{"Id":3,"FirstName":"Sample"}]}';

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
     * A token, the ids and a page of contacts are read through the real handler, each request as documented.
     */
    public function test_a_token_the_ids_and_a_page_of_contacts_are_read_through_the_real_handler(): void
    {
        $listener = $this->listen(self::$trusted, 'body', self::ANSWER);
        $api = $this->api($listener);

        $ids = $api->contactIds('transport-key', null);
        $contacts = $api->contactsById('transport-key', null, [3]);

        $this->assertSame([3, 4], $ids);
        $this->assertIsArray($contacts);
        $this->assertSame([3], array_map(static fn (array $contact): mixed => $contact['Id'], $contacts));
        $requests = $listener->requests();
        $this->assertCount(3, $requests, 'One token, the ids and one page.');
        $this->assertSame('POST /auth/token HTTP/1.1', $requests[0]['line']);
        $this->assertSame('Basic '.base64_encode('APIKEY:transport-key'), $requests[0]['headers']['authorization'] ?? null);
        $this->assertSame('grant_type=client_credentials&scope=auto', $requests[0]['body']);
        $this->assertStringStartsWith('GET /v2.3/accounts/7/contacts?', $requests[1]['line']);
        $this->assertSame('Bearer transport-token', $requests[1]['headers']['authorization'] ?? null);
        $this->assertStringContainsString('idsOnly=true', $requests[1]['line']);
    }

    /**
     * A redirect is answered as its status and not followed.
     */
    public function test_a_redirect_is_answered_as_its_status_and_not_followed(): void
    {
        $listener = $this->listen(self::$trusted, 'redirect');

        $answer = $this->api($listener)->account('transport-key');

        $this->assertInstanceOf(Refusal::class, $answer);
        $this->assertSame('The account answered the token with status 302.', $answer->message);
        $this->assertCount(1, $listener->requests(), 'The redirect is not followed.');
    }

    /**
     * An answer past the size limit, with no length declared, is the plugin's own fault.
     */
    public function test_an_answer_past_the_size_limit_is_the_plugins_own_fault(): void
    {
        $listener = $this->listen(self::$trusted, 'largeUnsized');

        $this->expectException(PluginFailure::class);
        $this->expectExceptionMessage('The account\'s answer was larger than the plugin takes.');
        $this->api($listener, TlsListener::LARGE_BYTES - 1)->account('transport-key');
    }

    /**
     * A certificate from an authority not trusted is never spoken to.
     */
    public function test_a_certificate_from_an_authority_not_trusted_is_never_spoken_to(): void
    {
        $listener = $this->listen(self::$untrusted, 'body', self::ANSWER);

        try {
            $this->api($listener)->account('transport-key');
            $this->fail('A certificate that does not verify is no answer.');
        } catch (ConnectionException $failed) {
            $this->assertStringNotContainsString('transport-key', $failed->getMessage());
        }
        $this->assertSame([], $listener->requests(), 'Nothing is sent over a connection whose certificate failed.');
    }

    /**
     * The options every call is made with give a request the time left of the budget, as the real handler takes it.
     */
    public function test_a_request_is_given_what_is_left_of_the_budget_through_the_real_handler(): void
    {
        $listener = $this->listen(self::$trusted, 'body', self::ANSWER);
        $api = $this->api($listener);
        $api->begin();

        $this->assertSame(7, $api->account('transport-key'), 'A time limit of a fraction of a second is one the library takes.');
        $this->assertLessThan(IntegrationSettings::DEFAULT_CALL_SECONDS, AccountApi::BUDGET_SECONDS);
    }

    /**
     * Every request asks for its answer compressed, and a compressed answer is read through the real handler.
     */
    public function test_every_request_asks_for_a_compressed_answer_and_one_is_read_through_the_real_handler(): void
    {
        $listener = $this->listen(self::$trusted, 'gzipBody', self::ANSWER);

        $ids = $this->api($listener)->contactIds('transport-key', null);

        $this->assertSame([3, 4], $ids);
        $requests = $listener->requests();
        $this->assertCount(2, $requests, 'One token and the ids.');
        foreach ($requests as $request) {
            $this->assertSame(AccountApi::COMPRESSION, $request['headers']['accept-encoding'] ?? null);
        }
    }

    /**
     * A small compressed answer that unpacks past the size limit is refused through the real handler.
     */
    public function test_a_compressed_answer_that_unpacks_past_the_size_limit_is_refused_through_the_real_handler(): void
    {
        $limit = 5_000;
        $body = '{"access_token":"'.str_repeat('a', 20 * $limit).'"}';
        $this->assertLessThan($limit, strlen((string) gzencode($body)), 'What comes is well inside the limit.');
        $listener = $this->listen(self::$trusted, 'gzipBody', $body);

        $answer = $this->api($listener, $limit)->account('transport-key');

        $this->assertInstanceOf(Refusal::class, $answer);
        $this->assertSame('The account\'s answer for the token was larger than the plugin takes.', $answer->message);
    }

    /**
     * The requests of one call of the plugin go by one connection, and the next call sets up its own.
     */
    public function test_the_requests_of_one_call_go_by_one_connection_and_the_next_call_by_its_own(): void
    {
        $listener = $this->listen(self::$trusted, 'keepAlive', self::ANSWER);
        $api = $this->api($listener);

        $api->begin();
        $this->assertSame([3, 4], $api->contactIds('transport-key', null));
        $this->assertIsArray($api->contactsById('transport-key', null, [3]));
        $api->begin();
        $this->assertIsArray($api->contactsById('transport-key', null, [3]));

        $this->assertSame([1, 1, 1, 2], array_column($listener->requests(), 'connection'), 'A token, the ids and a page by one connection; the next call by a new one.');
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
     * The API under test: the real client, both addresses at the listener, the test's own authority
     * trusted, and a pause that only records.
     *
     * @param  TlsListener  $listener  The listener.
     * @param  int  $maximumBytes  The largest answer taken.
     */
    private function api(TlsListener $listener, int $maximumBytes = AccountApi::MAXIMUM_BYTES): AccountApi
    {
        $clock = new SteppingClock(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
        $base = 'https://localhost:'.$listener->port;

        return new AccountApi(new Factory, $clock, new RecordedPause($clock), $base.'/auth/token', $base.'/v2.3', self::$trusted['authority'], $maximumBytes);
    }
}
