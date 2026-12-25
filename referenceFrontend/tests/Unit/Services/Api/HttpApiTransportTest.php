<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Api;

use App\ApiClient\ApiClient;
use App\ApiClient\ApiPool;
use App\ApiClient\Health;
use App\ApiClient\PendingCall;
use App\ApiClient\Refusal;
use App\Enums\SignInRefusal;
use App\Http\Middleware\TraceRequest;
use App\Services\Api\ApiCallLog;
use App\Services\Api\ApiCallStarts;
use App\Services\Api\BrowserHandle;
use App\Services\Api\CallerAddress;
use App\Services\Api\HttpApiTransport;
use App\Services\Api\RecordingApiTransport;
use App\Services\Api\RequestDeadline;
use App\Support\Api\ApiCallRecord;
use App\Support\FrontendWiring;
use Carbon\CarbonImmutable;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\NetworkTimeoutException;
use GuzzleHttp\Exception\ResponseTransferException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Events\Dispatcher;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request as SentRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Log\Context\Repository;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Tests\Support\FakeAccessTokens;
use Tests\Support\FakeApiTransport;
use Tests\Support\FixedClock;
use Tests\Support\MemoryLogger;

/**
 * The HTTP transport to the API: what a call carries, how a refusal, an unreachable server, a redirect and a body
 * outside the envelope are answered, and a token the API did not take renewed once and the call made once more.
 */
final class HttpApiTransportTest extends TestCase
{
    private Factory $http;

    private MemoryLogger $log;

    private FixedClock $clock;

    private RequestDeadline $deadline;

    private BrowserHandle $handle;

    private ApiCallStarts $starts;

    /** A handle as the server gives one. */
    private const string HANDLE = 'aBrowserHandleOfFortyLettersAndDigits123';

    /** Another handle as the server gives one. */
    private const string OTHER_HANDLE = 'anotherBrowserHandleOfFortyLettersAnd456';

    /** The key of a piece of hardware that is a browser, as the frontend keeps it. */
    private const string HARDWARE_KEY = 'mhk_hardwareKeyOfTheScreen0123456789';

    /** The deadline of the request the transport serves, in seconds. */
    private const int DEADLINE_SECONDS = 50;

    /** How long a write waits for its answer, in seconds. */
    private const int WRITE_WAIT_SECONDS = 35;

    /** The most calls of a round in flight at once. */
    private const int POOL_CONCURRENCY = 4;

    public function test_a_call_carries_the_key_the_token_the_persons_address_and_the_request_id(): void
    {
        $this->http->fake(['https://api.example/api/v1/health' => Factory::response(['etag' => '"r3a9c1e5b7d2f4a6c8e0b1d3f5a7c9e2b"', 'status' => 'ok', 'checks' => []])]);

        $answer = $this->transport(new FakeAccessTokens('personToken'), '203.0.113.9')->send('GET', '/api/v1/health', [], null, []);

        $this->assertSame(200, $answer->status());
        $sent = $this->onlySent();
        $this->assertSame('GET', $sent->method());
        $this->assertSame('mhk_front_secret', $sent->header('MH-Integration-Key')[0]);
        $this->assertSame('Bearer personToken', $sent->header('Authorization')[0]);
        $this->assertSame('203.0.113.9', $sent->header('MH-Caller-Address')[0]);
        $this->assertSame('requestId123', $sent->header('MH-Request-Id')[0]);
        $this->assertSame('application/json', $sent->header('Accept')[0]);
    }

    public function test_with_nobody_signed_in_the_key_goes_alone(): void
    {
        $this->http->fake(['*' => Factory::response(['etag' => '"r3a9c1e5b7d2f4a6c8e0b1d3f5a7c9e2b"', 'status' => 'ok', 'checks' => []])]);

        $this->transport(new FakeAccessTokens, '198.51.100.7')->send('GET', '/api/v1/health', [], null, []);

        $sent = $this->onlySent();
        $this->assertFalse($sent->hasHeader('Authorization'));
        $this->assertTrue($sent->hasHeader('MH-Integration-Key'));
    }

    public function test_the_query_the_body_and_the_operations_own_headers_are_sent(): void
    {
        $this->http->fake(['*' => Factory::response(['ok' => true], 201)]);

        $this->transport(new FakeAccessTokens('token'), '198.51.100.7')
            ->send('POST', '/api/v1/things', ['cursor' => 'a b', 'limit' => '5'], ['name' => 'A thing'], ['Idempotency-Key' => 'key1']);

        $sent = $this->onlySent();
        $this->assertSame('https://api.example/api/v1/things?cursor=a%20b&limit=5', $sent->url());
        $this->assertSame('{"name":"A thing"}', $sent->body());
        $this->assertSame('application/json', $sent->header('Content-Type')[0]);
        $this->assertSame('key1', $sent->header('Idempotency-Key')[0]);
    }

    public function test_an_opaque_body_is_sent_as_it_is_with_its_type(): void
    {
        $this->http->fake(['*' => Factory::response('', 204)]);

        $this->transport(new FakeAccessTokens, '198.51.100.7')->send('POST', '/api/v1/hooks', [], 'a=1&b=2', ['Content-Type' => 'application/x-www-form-urlencoded']);

        $sent = $this->onlySent();
        $this->assertSame('a=1&b=2', $sent->body());
        $this->assertSame('application/x-www-form-urlencoded', $sent->header('Content-Type')[0]);
    }

    public function test_a_unix_socket_is_never_stated_as_the_persons_address(): void
    {
        $this->http->fake(['*' => Factory::response(['etag' => '"r3a9c1e5b7d2f4a6c8e0b1d3f5a7c9e2b"', 'status' => 'ok', 'checks' => []])]);

        $this->transport(new FakeAccessTokens, 'unix:')->send('GET', '/api/v1/health', [], null, []);

        $this->assertFalse($this->onlySent()->hasHeader('MH-Caller-Address'));
    }

    public function test_the_apis_refusal_reaches_the_client_as_a_refusal(): void
    {
        $this->http->fake(['*' => Factory::response(['error' => ['code' => 'notFound', 'message' => 'Not found.', 'devMessage' => 'No such record.', 'fields' => []]], 404)]);

        $answer = (new ApiClient($this->transport(new FakeAccessTokens('token'), '198.51.100.7')))->readHealth();

        $this->assertInstanceOf(Refusal::class, $answer);
        $this->assertSame('notFound', $answer->error->code);
    }

    public function test_a_server_that_cannot_be_reached_is_answered_as_unavailable(): void
    {
        $this->http->fake(static function (): never {
            throw new ConnectionException('Connection refused');
        });

        $answer = (new ApiClient($this->transport(new FakeAccessTokens, '198.51.100.7')))->readHealth();

        $this->assertInstanceOf(Refusal::class, $answer);
        $this->assertSame('unavailable', $answer->error->code);
        $this->assertTrue($this->log->has('warning', 'The API could not be reached'));
    }

    public function test_a_failure_that_is_not_the_envelope_is_answered_as_unexpected(): void
    {
        $this->http->fake(['*' => Factory::response('<html>Bad gateway</html>', 502)]);

        $answer = (new ApiClient($this->transport(new FakeAccessTokens, '198.51.100.7')))->readHealth();

        $this->assertInstanceOf(Refusal::class, $answer);
        $this->assertSame('unexpected', $answer->error->code);
        $this->assertTrue($this->log->has('warning', 'The API answered a failure that is not its envelope'));
    }

    public function test_a_redirect_is_not_followed_and_is_answered_as_unexpected(): void
    {
        $this->http->fake([
            'https://api.example/*' => Factory::response('', 302, ['Location' => 'https://elsewhere.example/api/v1/health']),
            'https://elsewhere.example/*' => Factory::response(['etag' => '"r3a9c1e5b7d2f4a6c8e0b1d3f5a7c9e2b"', 'status' => 'ok', 'checks' => []]),
        ]);

        $answer = (new ApiClient($this->transport(new FakeAccessTokens('token'), '198.51.100.7')))->readHealth();

        $this->assertInstanceOf(Refusal::class, $answer);
        $this->assertSame('unexpected', $answer->error->code);
        $this->assertSame('https://api.example/api/v1/health', $this->onlySent()->url());
        $this->assertTrue($this->log->has('warning', 'The API answered a redirect, which is not followed'));
    }

    public function test_no_credential_for_a_call_made_with_a_token_whose_renewal_is_refused_ends_the_sign_in_here(): void
    {
        $this->http->fake(['*' => Factory::response(self::noCredential(), 401)]);
        $tokens = new FakeAccessTokens('endedToken', SignInRefusal::Refused);

        $answer = (new ApiClient($this->transport($tokens, '198.51.100.7')))->readHealth();

        $this->assertTrue($tokens->wasRefused);
        $this->assertInstanceOf(Refusal::class, $answer);
        $this->assertSame('noCredential', $answer->error->code);
        $this->assertCount(1, $this->http->recorded());
    }

    public function test_the_frontends_own_key_refused_beside_a_good_token_keeps_the_sign_in_and_is_answered_as_unavailable(): void
    {
        $this->http->fake(['*' => Factory::response(self::noCredential(), 401)]);
        $tokens = new FakeAccessTokens('goodToken', SignInRefusal::Unavailable);

        $answer = (new ApiClient($this->transport($tokens, '198.51.100.7')))->readHealth();

        $this->assertFalse($tokens->wasRefused);
        $this->assertSame(1, $tokens->notTaken);
        $this->assertInstanceOf(Refusal::class, $answer);
        $this->assertSame('unavailable', $answer->error->code);
        $this->assertCount(1, $this->http->recorded());
    }

    public function test_a_token_the_api_did_not_take_is_renewed_and_the_call_made_once_more_with_the_new_one(): void
    {
        $this->http->fake(static fn (SentRequest $sent): PromiseInterface => $sent->header('Authorization') === ['Bearer newToken']
            ? Factory::response(['etag' => '"r3a9c1e5b7d2f4a6c8e0b1d3f5a7c9e2b"', 'status' => 'ok', 'checks' => []])
            : Factory::response(self::noCredential(), 401));
        $tokens = new FakeAccessTokens('staleToken', 'newToken');

        $answer = (new ApiClient($this->transport($tokens, '198.51.100.7')))->readHealth();

        $this->assertInstanceOf(Health::class, $answer);
        $this->assertFalse($tokens->wasRefused);
        $this->assertCount(2, $this->http->recorded());
    }

    public function test_a_renewed_token_the_api_still_does_not_take_keeps_the_sign_in_and_is_answered_as_unavailable(): void
    {
        $this->http->fake(['*' => Factory::response(self::noCredential(), 401)]);
        $tokens = new FakeAccessTokens('staleToken', 'newToken');

        $answer = (new ApiClient($this->transport($tokens, '198.51.100.7')))->readHealth();

        $this->assertInstanceOf(Refusal::class, $answer);
        $this->assertSame('unavailable', $answer->error->code);
        $this->assertFalse($tokens->wasRefused);
        $this->assertSame(1, $tokens->notTaken);
        $this->assertCount(2, $this->http->recorded());
    }

    public function test_a_person_signed_in_whose_token_cannot_be_sent_now_is_answered_as_unavailable_without_a_call(): void
    {
        $tokens = new FakeAccessTokens(SignInRefusal::Unavailable);

        $answer = (new ApiClient($this->transport($tokens, '198.51.100.7')))->readHealth();

        $this->assertInstanceOf(Refusal::class, $answer);
        $this->assertSame('unavailable', $answer->error->code);
        $this->assertCount(0, $this->http->recorded());
    }

    public function test_a_call_waits_no_longer_than_the_request_has_left(): void
    {
        $waits = [];
        $this->http->fake(static function (SentRequest $sent, array $options) use (&$waits): PromiseInterface {
            $waits[] = $options['timeout'] ?? null;

            return Factory::response(['etag' => '"r3a9c1e5b7d2f4a6c8e0b1d3f5a7c9e2b"', 'status' => 'ok', 'checks' => []]);
        });
        $transport = $this->transport(new FakeAccessTokens('token'), '198.51.100.7');

        $transport->send('GET', '/api/v1/health', [], null, []);
        $this->clock->advance(self::DEADLINE_SECONDS - 4);
        $transport->send('GET', '/api/v1/health', [], null, []);

        $this->assertEqualsWithDelta((float) HttpApiTransport::TIMEOUT, $waits[0], 0.001);
        $this->assertEqualsWithDelta(4.0, $waits[1], 0.001);
    }

    public function test_past_the_requests_deadline_no_call_is_made_and_it_is_answered_as_unavailable(): void
    {
        $this->http->fake(['*' => Factory::response(['etag' => '"r3a9c1e5b7d2f4a6c8e0b1d3f5a7c9e2b"', 'status' => 'ok', 'checks' => []])]);
        $transport = $this->transport(new FakeAccessTokens('token'), '198.51.100.7');
        $this->deadline->start();
        $this->clock->advance(self::DEADLINE_SECONDS);

        $answer = (new ApiClient($transport))->readHealth();

        $this->assertInstanceOf(Refusal::class, $answer);
        $this->assertSame('unavailable', $answer->error->code);
        $this->assertCount(0, $this->http->recorded());
        $this->assertTrue($this->log->has('warning', 'The request has no time left for a call to the API, so it is not made'));
    }

    public function test_a_write_cut_off_after_it_was_sent_says_it_may_have_gone_through_and_never_to_try_again(): void
    {
        $this->http->fake(static function (SentRequest $sent): never {
            throw new ConnectionException('Operation timed out', 0, new NetworkTimeoutException('Operation timed out after 35000 milliseconds with 0 bytes received', $sent->toPsrRequest()));
        });

        $answer = $this->transport(new FakeAccessTokens('token'), '198.51.100.7')->send('POST', '/api/v1/things', [], ['name' => 'A thing'], ['Idempotency-Key' => 'key1']);

        $this->assertSame(504, $answer->status());
        $error = $answer->json('error');
        $this->assertIsArray($error);
        $this->assertSame('unexpected', $error['code']);
        $this->assertIsString($error['message']);
        $this->assertStringContainsString('may have gone through', $error['message']);
        $this->assertStringNotContainsStringIgnoringCase('try again', $error['message']);
        $this->assertTrue($this->log->has('warning', 'A write to the API was sent and not answered, so whether it was done is not known'));
    }

    public function test_a_write_that_could_not_connect_was_never_sent_and_is_answered_as_unavailable(): void
    {
        $this->http->fake(static function (SentRequest $sent): never {
            throw new ConnectionException('Connection refused', 0, new ConnectException('Failed to connect to api.example port 443: Connection refused', $sent->toPsrRequest()));
        });

        $answer = $this->transport(new FakeAccessTokens('token'), '198.51.100.7')->send('DELETE', '/api/v1/things/a', [], null, []);

        $this->assertSame(503, $answer->status());
        $this->assertSame('unavailable', $answer->json('error.code'));
    }

    public function test_a_write_answered_with_a_web_servers_error_page_may_have_gone_through(): void
    {
        $this->http->fake(['*' => Factory::response('<html>Gateway timeout</html>', 504)]);

        $answer = $this->transport(new FakeAccessTokens('token'), '198.51.100.7')->send('PATCH', '/api/v1/things/a', [], ['name' => 'B'], []);

        $this->assertSame('unexpected', $answer->json('error.code'));
        $message = $answer->json('error.message');
        $this->assertIsString($message);
        $this->assertStringContainsString('may have gone through', $message);
    }

    public function test_a_form_field_that_is_not_utf8_is_answered_as_malformed_and_never_sent(): void
    {
        $this->http->fake(['*' => Factory::response(['ok' => true], 201)]);

        $answer = $this->transport(new FakeAccessTokens('token'), '198.51.100.7')->send('POST', '/api/v1/things', [], ['name' => "A \xB1 thing"], []);

        $this->assertSame(400, $answer->status());
        $this->assertSame('invalidArgument', $answer->json('error.code'));
        $this->assertCount(0, $this->http->recorded());
        $this->assertTrue($this->log->has('info', 'A call held what cannot be sent, so it is not made'));
    }

    public function test_an_idempotency_key_with_a_control_character_is_answered_as_malformed_and_never_sent(): void
    {
        $this->http->fake(['*' => Factory::response(['ok' => true], 201)]);

        $answer = $this->transport(new FakeAccessTokens('token'), '198.51.100.7')->send('POST', '/api/v1/things', [], ['name' => 'A thing'], ['Idempotency-Key' => "0123456789abcdef\n0123456789abcdef"]);

        $this->assertSame(400, $answer->status());
        $this->assertSame('invalidArgument', $answer->json('error.code'));
        $this->assertCount(0, $this->http->recorded());
    }

    public function test_a_write_cut_off_after_an_error_status_may_have_gone_through(): void
    {
        $this->http->fake(static function (): never {
            throw new RequestException(new Response(new PsrResponse(502, ['Content-Type' => 'application/json'], '{"error":{"co')));
        });

        $answer = $this->transport(new FakeAccessTokens('token'), '198.51.100.7')->send('POST', '/api/v1/things', [], ['name' => 'A thing'], ['Idempotency-Key' => 'key1']);

        $this->assertSame(504, $answer->status());
        $this->assertSame('unexpected', $answer->json('error.code'));
        $message = $answer->json('error.message');
        $this->assertIsString($message);
        $this->assertStringContainsString('may have gone through', $message);
        $this->assertTrue($this->log->has('warning', 'The API answered a failure that is not its envelope'));
    }

    public function test_a_read_cut_off_after_an_error_status_is_unexpected(): void
    {
        $this->http->fake(static function (): never {
            throw new RequestException(new Response(new PsrResponse(500, [], 'partial')));
        });

        $answer = (new ApiClient($this->transport(new FakeAccessTokens('token'), '198.51.100.7')))->readHealth();

        $this->assertInstanceOf(Refusal::class, $answer);
        $this->assertSame('unexpected', $answer->error->code);
    }

    public function test_a_read_cut_off_after_a_success_status_is_answered_as_unavailable(): void
    {
        $this->http->fake(static fn (SentRequest $sent): PromiseInterface => Create::rejectionFor(new ResponseTransferException('cURL error 18: transfer closed', $sent->toPsrRequest(), new PsrResponse(200, ['Content-Type' => 'application/json'], '{"sta'))));

        $answer = $this->transport(new FakeAccessTokens('token'), '198.51.100.7')->send('GET', '/api/v1/health', [], null, []);

        $this->assertSame(503, $answer->status());
        $this->assertSame('unavailable', $answer->json('error.code'));
        $this->assertTrue($this->log->has('warning', 'The API could not be reached'));
    }

    public function test_a_read_cut_off_is_still_answered_as_unavailable(): void
    {
        $this->http->fake(static function (SentRequest $sent): never {
            throw new ConnectionException('Operation timed out', 0, new NetworkTimeoutException('Operation timed out', $sent->toPsrRequest()));
        });

        $answer = $this->transport(new FakeAccessTokens('token'), '198.51.100.7')->send('GET', '/api/v1/health', [], null, []);

        $this->assertSame('unavailable', $answer->json('error.code'));
    }

    public function test_a_write_waits_its_whole_wait_and_is_made_only_while_the_request_has_that_long_left(): void
    {
        $waits = [];
        $this->http->fake(static function (SentRequest $sent, array $options) use (&$waits): PromiseInterface {
            $waits[] = [$sent->method(), $options['timeout'] ?? null];

            return Factory::response(['ok' => true], 201);
        });
        $transport = $this->transport(new FakeAccessTokens('token'), '198.51.100.7');
        $this->deadline->start();

        $transport->send('POST', '/api/v1/things', [], ['name' => 'A'], []);
        $this->clock->advance(self::DEADLINE_SECONDS - self::WRITE_WAIT_SECONDS + 1);
        $refused = $transport->send('POST', '/api/v1/things', [], ['name' => 'B'], []);
        $transport->send('GET', '/api/v1/health', [], null, []);

        $this->assertSame(503, $refused->status());
        $this->assertSame('unavailable', $refused->json('error.code'));
        $this->assertTrue($this->log->has('warning', 'The request has no time left for a write to the API to be answered, so it is not made'));
        $this->assertCount(2, $waits);
        $this->assertSame('POST', $waits[0][0]);
        $this->assertEqualsWithDelta((float) self::WRITE_WAIT_SECONDS, $waits[0][1], 0.001);
        $this->assertSame('GET', $waits[1][0]);
    }

    public function test_after_the_sign_in_ended_in_this_request_no_call_goes_out_as_nobody(): void
    {
        $this->http->fake(['*' => Factory::response(['ok' => true], 201)]);

        $answer = $this->transport(new FakeAccessTokens(SignInRefusal::Refused), '198.51.100.7')->send('POST', '/api/v1/things', [], ['name' => 'A'], []);

        $this->assertSame(401, $answer->status());
        $this->assertSame('noCredential', $answer->json('error.code'));
        $this->assertCount(0, $this->http->recorded());
    }

    public function test_a_renewal_refused_in_the_call_leaves_the_rest_of_the_request_unsent(): void
    {
        $this->http->fake(['*' => Factory::response(self::noCredential(), 401)]);
        $tokens = new FakeAccessTokens('endedToken', SignInRefusal::Refused);
        $transport = $this->transport($tokens, '198.51.100.7');

        $transport->send('GET', '/api/v1/health', [], null, []);
        $later = $transport->send('POST', '/api/v1/things', [], ['name' => 'A'], []);

        $this->assertSame('noCredential', $later->json('error.code'));
        $this->assertCount(1, $this->http->recorded());
    }

    public function test_no_credential_for_a_call_made_without_a_token_ends_nothing(): void
    {
        $this->http->fake(['*' => Factory::response(self::noCredential(), 401)]);
        $tokens = new FakeAccessTokens;

        $answer = $this->transport($tokens, '198.51.100.7')->send('GET', '/api/v1/tokens/current', [], null, []);

        $this->assertFalse($tokens->wasRefused);
        $this->assertSame(0, $tokens->notTaken);
        $this->assertSame(401, $answer->status());
    }

    public function test_a_successful_answer_is_read_by_the_client(): void
    {
        $this->http->fake(['*' => Factory::response(['etag' => '"r3a9c1e5b7d2f4a6c8e0b1d3f5a7c9e2b"', 'status' => 'ok', 'checks' => []])]);

        $this->assertInstanceOf(Health::class, (new ApiClient($this->transport(new FakeAccessTokens, '198.51.100.7')))->readHealth());
    }

    public function test_a_first_party_call_carries_the_handle_the_device_and_the_frontends_address_and_no_marker(): void
    {
        $this->http->fake(['*' => Factory::response(['state' => 'signedIn'])]);
        $this->handle->arrived(self::HANDLE);

        $this->transport(new FakeAccessTokens('personToken'), '198.51.100.7', 'https://Members.Example.org/signIn', 'Browser/1.0')
            ->send('POST', '/api/v1/frontendSignIns/passwords', [], ['address' => 'a@example.org'], [HttpApiTransport::FIRST_PARTY_MARKER => '1', HttpApiTransport::KEY_ONLY_MARKER => '1']);

        $sent = $this->onlySent();
        $this->assertSame(self::HANDLE, $sent->header('MH-Browser-Session')[0]);
        $this->assertSame('Browser/1.0', $sent->header('MH-Caller-Device')[0]);
        $this->assertSame('https://members.example.org', $sent->header('MH-Frontend-Origin')[0]);
        $this->assertSame('mhk_front_secret', $sent->header('MH-Integration-Key')[0]);
        $this->assertSame('198.51.100.7', $sent->header('MH-Caller-Address')[0]);
        $this->assertFalse($sent->hasHeader('MH-First-Party'));
        $this->assertFalse($sent->hasHeader('MH-Key-Only'));
    }

    public function test_a_call_that_is_not_first_party_carries_its_own_address_and_neither_of_the_two_and_keeps_no_handle_its_answer_gives(): void
    {
        $this->http->fake(['*' => Factory::response(['etag' => '"r3a9c1e5b7d2f4a6c8e0b1d3f5a7c9e2b"', 'status' => 'ok', 'checks' => []], 200, ['MH-Browser-Session' => self::OTHER_HANDLE])]);
        $this->handle->arrived(self::HANDLE);

        $this->transport(new FakeAccessTokens('personToken'), '198.51.100.7', 'https://members.example.org/', 'Browser/1.0')->send('GET', '/api/v1/health', [], null, []);

        $sent = $this->onlySent();
        $this->assertFalse($sent->hasHeader('MH-Browser-Session'));
        $this->assertFalse($sent->hasHeader('MH-Caller-Device'));
        $this->assertSame('https://members.example.org', $sent->header('MH-Frontend-Origin')[0], 'Every call states the frontend\'s own address, so a link it causes lands there.');
        $this->assertSame(self::HANDLE, $this->handle->current());
        $this->assertNull($this->handle->toWrite());
    }

    public function test_a_browser_with_no_handle_sends_none_and_says_nothing_of_a_device_it_does_not_name(): void
    {
        $this->http->fake(['*' => Factory::response(['state' => 'signedIn'])]);

        $this->transport(new FakeAccessTokens, '198.51.100.7', 'https://members.example.org/', null)
            ->send('POST', '/api/v1/frontendSignIns/passwords', [], [], [HttpApiTransport::FIRST_PARTY_MARKER => '1']);

        $sent = $this->onlySent();
        $this->assertFalse($sent->hasHeader('MH-Browser-Session'));
        $this->assertFalse($sent->hasHeader('MH-Caller-Device'));
        $this->assertTrue($sent->hasHeader('MH-Frontend-Origin'));
    }

    public function test_what_the_browser_says_it_is_is_cut_to_two_hundred_characters(): void
    {
        $this->http->fake(['*' => Factory::response(['state' => 'signedIn'])]);

        $this->transport(new FakeAccessTokens, '198.51.100.7', 'https://members.example.org/', str_repeat('é', 150).str_repeat('b', 100))
            ->send('POST', '/api/v1/frontendSignIns/passwords', [], [], [HttpApiTransport::FIRST_PARTY_MARKER => '1']);

        $this->assertSame(str_repeat('é', 150).str_repeat('b', 50), $this->onlySent()->header('MH-Caller-Device')[0]);
    }

    public function test_an_address_the_browser_used_that_is_not_the_frontends_own_is_never_stated(): void
    {
        $this->http->fake(['*' => Factory::response(['state' => 'signedIn'])]);

        $this->transport(new FakeAccessTokens, '198.51.100.7', 'https://attacker.example/', 'Browser/1.0')
            ->send('POST', '/api/v1/frontendSignIns/passwords', [], [], [HttpApiTransport::FIRST_PARTY_MARKER => '1']);

        $this->assertSame('https://members.example.org', $this->onlySent()->header('MH-Frontend-Origin')[0]);
    }

    public function test_the_handle_an_answer_gives_replaces_the_old_one_for_the_next_call_and_the_cookie(): void
    {
        $this->http->fake(['*' => $this->http->sequence()
            ->push(['state' => 'secondFactorNeeded'], 200, ['MH-Browser-Session' => self::OTHER_HANDLE])
            ->push(['state' => 'signedIn'])]);
        $this->handle->arrived(self::HANDLE);
        $transport = $this->transport(new FakeAccessTokens, '198.51.100.7', 'https://members.example.org/', 'Browser/1.0');

        $transport->send('POST', '/api/v1/frontendSignIns/passwords', [], [], [HttpApiTransport::FIRST_PARTY_MARKER => '1']);
        $transport->send('POST', '/api/v1/frontendSignIns/secondFactorAnswers', [], [], [HttpApiTransport::FIRST_PARTY_MARKER => '1']);

        $recorded = $this->http->recorded();
        $this->assertCount(2, $recorded);
        $second = $recorded->get(1);
        $this->assertIsArray($second);
        $this->assertSame(self::OTHER_HANDLE, $second[0]->header('MH-Browser-Session')[0]);
        $this->assertSame(self::OTHER_HANDLE, $this->handle->toWrite());
    }

    public function test_a_refusal_that_gives_a_handle_replaces_it_too(): void
    {
        $this->http->fake(['*' => Factory::response(['error' => ['code' => 'signInRefused', 'message' => 'No.', 'devMessage' => 'No.', 'fields' => []]], 422, ['MH-Browser-Session' => self::OTHER_HANDLE])]);

        $answer = $this->transport(new FakeAccessTokens, '198.51.100.7', 'https://members.example.org/', 'Browser/1.0')
            ->send('POST', '/api/v1/frontendSignIns/passwords', [], [], [HttpApiTransport::FIRST_PARTY_MARKER => '1']);

        $this->assertSame(422, $answer->status());
        $this->assertSame(self::OTHER_HANDLE, $this->handle->current());
    }

    public function test_a_handle_not_of_the_shape_the_server_gives_is_not_kept(): void
    {
        $this->http->fake(['*' => Factory::response(['state' => 'signedIn'], 200, ['MH-Browser-Session' => 'short; Path=/'])]);
        $this->handle->arrived(self::HANDLE);

        $this->transport(new FakeAccessTokens, '198.51.100.7', 'https://members.example.org/', 'Browser/1.0')
            ->send('POST', '/api/v1/frontendSignIns/passwords', [], [], [HttpApiTransport::FIRST_PARTY_MARKER => '1']);

        $this->assertSame(self::HANDLE, $this->handle->current());
        $this->assertNull($this->handle->toWrite());
        $this->assertTrue($this->log->has('warning', 'The API answered a browser handle that is not of the shape it gives, so it is not kept'));
    }

    public function test_a_key_only_call_carries_no_token_whoever_is_signed_in_and_asks_no_renewal(): void
    {
        $this->http->fake(['*' => Factory::response(self::noCredential(), 401)]);
        $tokens = new FakeAccessTokens('personToken', 'renewedToken');

        $answer = $this->transport($tokens, '198.51.100.7', 'https://members.example.org/', 'Browser/1.0')
            ->send('POST', '/api/v1/frontendSignIns/passwords', [], [], [HttpApiTransport::FIRST_PARTY_MARKER => '1', HttpApiTransport::KEY_ONLY_MARKER => '1']);

        $this->assertSame(401, $answer->status());
        $this->assertFalse($this->onlySent()->hasHeader('Authorization'));
        $this->assertSame(0, $tokens->notTaken);
        $this->assertFalse($tokens->wasRefused);
    }

    public function test_a_key_only_call_is_made_after_the_sign_in_ended_in_this_request(): void
    {
        $this->http->fake(['*' => Factory::response(['state' => 'signedIn'])]);

        $answer = $this->transport(new FakeAccessTokens(SignInRefusal::Refused), '198.51.100.7', 'https://members.example.org/', 'Browser/1.0')
            ->send('POST', '/api/v1/frontendSignIns/passwords', [], [], [HttpApiTransport::FIRST_PARTY_MARKER => '1', HttpApiTransport::KEY_ONLY_MARKER => '1']);

        $this->assertSame(200, $answer->status());
        $this->assertFalse($this->onlySent()->hasHeader('Authorization'));
    }

    public function test_a_first_party_call_with_a_token_carries_both(): void
    {
        $this->http->fake(['*' => Factory::response(['id' => 'proof1', 'etag' => '"rd75d58757c6bd2ad2f18cb1df78578a1"'])]);
        $this->handle->arrived(self::HANDLE);

        $this->transport(new FakeAccessTokens('personToken'), '198.51.100.7', 'https://members.example.org/', 'Browser/1.0')
            ->send('POST', '/api/v1/frontendReauthentications', [], [], [HttpApiTransport::FIRST_PARTY_MARKER => '1']);

        $sent = $this->onlySent();
        $this->assertSame('Bearer personToken', $sent->header('Authorization')[0]);
        $this->assertSame(self::HANDLE, $sent->header('MH-Browser-Session')[0]);
    }

    public function test_a_first_party_call_with_no_frontend_addresses_set_stops_loudly(): void
    {
        $this->http->fake(['*' => Factory::response(['state' => 'signedIn'])]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('MH_FRONTEND_ORIGINS is not set');

        $this->transport(new FakeAccessTokens, '198.51.100.7', 'https://members.example.org/', 'Browser/1.0', '')
            ->send('POST', '/api/v1/frontendSignIns/passwords', [], [], [HttpApiTransport::FIRST_PARTY_MARKER => '1']);
    }

    public function test_a_call_for_the_hardware_carries_its_key_beside_the_frontends_with_the_browsers_address_and_no_token(): void
    {
        $this->http->fake(['*' => Factory::response(['etag' => '"r3a9c1e5b7d2f4a6c8e0b1d3f5a7c9e2b"', 'status' => 'ok', 'checks' => []])]);

        $this->transport(new FakeAccessTokens('personToken'), '203.0.113.9')->withCallerKey(self::HARDWARE_KEY)->send('GET', '/api/v1/health', [], null, []);

        $sent = $this->onlySent();
        $this->assertSame(self::HARDWARE_KEY, $sent->header('MH-Caller-Key')[0]);
        $this->assertSame('mhk_front_secret', $sent->header('MH-Integration-Key')[0]);
        $this->assertSame('203.0.113.9', $sent->header('MH-Caller-Address')[0]);
        $this->assertSame('requestId123', $sent->header('MH-Request-Id')[0]);
        $this->assertFalse($sent->hasHeader('Authorization'), 'The person signed in through the browser is not the caller.');
    }

    public function test_a_call_for_the_hardware_marked_first_party_carries_no_handle_and_none_of_the_first_party_headers(): void
    {
        $this->http->fake(['*' => Factory::response(['state' => 'signedIn'], 200, ['MH-Browser-Session' => self::OTHER_HANDLE])]);
        $this->handle->arrived(self::HANDLE);

        $this->transport(new FakeAccessTokens('personToken'), '198.51.100.7', 'https://members.example.org/', 'Browser/1.0')->withCallerKey(self::HARDWARE_KEY)
            ->send('POST', '/api/v1/frontendSignIns/passwords', [], [], [HttpApiTransport::FIRST_PARTY_MARKER => '1']);

        $sent = $this->onlySent();
        $this->assertSame(self::HARDWARE_KEY, $sent->header('MH-Caller-Key')[0]);
        foreach (['Authorization', 'MH-Browser-Session', 'MH-Caller-Device', 'MH-First-Party'] as $header) {
            $this->assertFalse($sent->hasHeader($header), "A call for the hardware carries no {$header}.");
        }
        $this->assertSame(self::HANDLE, $this->handle->current(), 'No handle its answer gives is kept.');
    }

    public function test_a_call_for_the_hardware_is_made_where_the_persons_sign_in_ended_and_no_operations_header_replaces_the_key(): void
    {
        $this->http->fake(['*' => Factory::response(['etag' => '"r3a9c1e5b7d2f4a6c8e0b1d3f5a7c9e2b"', 'status' => 'ok', 'checks' => []])]);

        $this->transport(new FakeAccessTokens(SignInRefusal::Refused), '198.51.100.7')->withCallerKey(self::HARDWARE_KEY)
            ->send('GET', '/api/v1/health', [], null, ['MH-Caller-Key' => 'anotherValue']);

        $sent = $this->onlySent();
        $this->assertSame([self::HARDWARE_KEY], $sent->header('MH-Caller-Key'));
        $this->assertFalse($sent->hasHeader('Authorization'));
    }

    public function test_a_call_with_no_hardware_key_carries_no_hardware_header_and_other_tokens_keep_the_hardwares_key(): void
    {
        $this->http->fake(['*' => Factory::response(['etag' => '"r3a9c1e5b7d2f4a6c8e0b1d3f5a7c9e2b"', 'status' => 'ok', 'checks' => []])]);

        $this->transport(new FakeAccessTokens('personToken'), '198.51.100.7')->send('GET', '/api/v1/health', [], null, []);
        $this->transport(new FakeAccessTokens, '198.51.100.7')->withCallerKey(self::HARDWARE_KEY)->withTokens(new FakeAccessTokens('otherToken'))->send('GET', '/api/v1/health', [], null, []);

        $this->http->assertSentCount(2);
        $this->http->assertSent(static fn (SentRequest $sent): bool => ! $sent->hasHeader('MH-Caller-Key') && $sent->header('Authorization') === ['Bearer personToken']);
        $this->http->assertSent(static fn (SentRequest $sent): bool => $sent->header('MH-Caller-Key') === [self::HARDWARE_KEY] && ! $sent->hasHeader('Authorization'));
    }

    public function test_the_hardwares_key_is_in_no_log_line_and_no_answer_of_a_call_that_failed(): void
    {
        $this->http->fake(['*' => Factory::response('<html>Bad gateway</html>', 502)]);

        $answer = (new ApiClient($this->transport(new FakeAccessTokens, '198.51.100.7')->withCallerKey(self::HARDWARE_KEY)))->readHealth();

        $this->assertInstanceOf(Refusal::class, $answer);
        $this->assertSame('unexpected', $answer->error->code);
        $this->assertNotSame([], $this->log->entries());
        $this->assertStringNotContainsString(self::HARDWARE_KEY, (string) json_encode($this->log->entries()));
        $this->assertStringNotContainsString(self::HARDWARE_KEY, (string) json_encode($answer->error));
    }

    public function test_calls_sent_together_each_carry_the_key_the_token_the_address_and_the_request_id(): void
    {
        $this->http->fake(['*' => Factory::response(self::health())]);

        $answers = $this->transport(new FakeAccessTokens('personToken'), '203.0.113.9')
            ->sendTogether(['health' => $this->call('/api/v1/health'), 'sessions' => $this->call('/api/v1/sessions', ['cursor' => 'a b', 'limit' => '5'])]);

        $this->assertSame(['health', 'sessions'], array_keys($answers));
        $this->assertSame(200, $answers['sessions']->status());
        $sent = $this->sentRequests();
        $this->assertCount(2, $sent);
        $this->assertSame(['https://api.example/api/v1/health', 'https://api.example/api/v1/sessions?cursor=a%20b&limit=5'], array_map(static fn (SentRequest $one): string => $one->url(), $sent));
        foreach ($sent as $one) {
            $this->assertSame('GET', $one->method());
            $this->assertSame('mhk_front_secret', $one->header('MH-Integration-Key')[0]);
            $this->assertSame('Bearer personToken', $one->header('Authorization')[0]);
            $this->assertSame('203.0.113.9', $one->header('MH-Caller-Address')[0]);
            $this->assertSame('requestId123', $one->header('MH-Request-Id')[0]);
            $this->assertSame('application/json', $one->header('Accept')[0]);
        }
    }

    public function test_a_call_sent_together_and_the_same_call_sent_alone_send_the_same_request_header_for_header(): void
    {
        $this->http->fake(['*' => Factory::response(self::health())]);
        $transport = $this->transport(new FakeAccessTokens('personToken'), '203.0.113.9', '/', 'Browser/1.0');

        $transport->send('GET', '/api/v1/sessions', ['limit' => '5'], null, ['If-None-Match' => '"r1"']);
        $transport->sendTogether([$this->call('/api/v1/sessions', ['limit' => '5'], ['If-None-Match' => '"r1"'])]);

        [$alone, $together] = $this->sentRequests();
        $this->assertSame($alone->method(), $together->method());
        $this->assertSame($alone->url(), $together->url());
        $this->assertSame($alone->body(), $together->body());
        $headers = static function (SentRequest $sent): array {
            $all = $sent->headers();
            ksort($all);

            return $all;
        };
        $this->assertSame($headers($alone), $headers($together));
    }

    public function test_a_call_sent_together_that_cannot_reach_the_server_is_unavailable_and_the_others_are_answered(): void
    {
        $this->http->fake([
            'https://api.example/api/v1/health' => static fn (SentRequest $sent): never => throw new ConnectionException('Connection refused'),
            'https://api.example/api/v1/organization' => Factory::response(['ok' => true]),
        ]);

        $answers = $this->transport(new FakeAccessTokens('token'), '198.51.100.7')
            ->sendTogether(['health' => $this->call('/api/v1/health'), 'organization' => $this->call('/api/v1/organization')]);

        $this->assertSame(503, $answers['health']->status());
        $this->assertSame('unavailable', $answers['health']->json('error.code'));
        $this->assertSame(200, $answers['organization']->status());
        $this->assertTrue($this->log->has('warning', 'The API could not be reached'));
    }

    public function test_a_call_sent_together_cut_off_after_a_success_status_is_unavailable_and_the_others_are_answered(): void
    {
        $this->http->fake([
            'https://api.example/api/v1/health' => static fn (SentRequest $sent): PromiseInterface => Create::rejectionFor(new ResponseTransferException('cURL error 18: transfer closed', $sent->toPsrRequest(), new PsrResponse(200, ['Content-Type' => 'application/json'], '{"sta'))),
            'https://api.example/api/v1/organization' => Factory::response(['ok' => true]),
        ]);

        $answers = $this->transport(new FakeAccessTokens('token'), '198.51.100.7')
            ->sendTogether(['health' => $this->call('/api/v1/health'), 'organization' => $this->call('/api/v1/organization')]);

        $this->assertSame(503, $answers['health']->status());
        $this->assertSame('unavailable', $answers['health']->json('error.code'));
        $this->assertSame(200, $answers['organization']->status());
        $this->assertTrue($this->log->has('warning', 'The API could not be reached'));
    }

    public function test_a_call_sent_together_keeps_no_handle_its_answer_gives(): void
    {
        $this->http->fake(['*' => Factory::response(self::health(), 200, ['MH-Browser-Session' => self::OTHER_HANDLE])]);
        $this->handle->arrived(self::HANDLE);

        $this->transport(new FakeAccessTokens('personToken'), '198.51.100.7', 'https://members.example.org/', 'Browser/1.0')
            ->sendTogether([$this->call('/api/v1/health'), $this->call('/api/v1/organization')]);

        $this->assertCount(2, $this->http->recorded());
        $this->assertSame(self::HANDLE, $this->handle->current());
        $this->assertNull($this->handle->toWrite());
    }

    public function test_a_call_sent_together_answered_with_a_redirect_is_not_followed_and_nothing_goes_where_it_points(): void
    {
        $this->http->fake([
            'https://api.example/*' => Factory::response('', 302, ['Location' => 'https://elsewhere.example/api/v1/health']),
            'https://elsewhere.example/*' => Factory::response(self::health()),
        ]);

        $answers = $this->transport(new FakeAccessTokens('token'), '198.51.100.7')->withCallerKey(self::HARDWARE_KEY)->sendTogether([$this->call('/api/v1/health')]);

        $this->assertSame('unexpected', $answers[0]->json('error.code'));
        $this->assertSame('https://api.example/api/v1/health', $this->onlySent()->url());
        $this->assertTrue($this->log->has('warning', 'The API answered a redirect, which is not followed'));
    }

    public function test_a_call_sent_together_answered_with_a_failure_that_is_not_the_envelope_is_unexpected(): void
    {
        $this->http->fake([
            'https://api.example/api/v1/health' => Factory::response('<html>Bad gateway</html>', 502),
            'https://api.example/api/v1/sessions' => static fn (): never => throw new RequestException(new Response(new PsrResponse(500, [], 'partial'))),
        ]);

        $answers = $this->transport(new FakeAccessTokens('token'), '198.51.100.7')->sendTogether([$this->call('/api/v1/health'), $this->call('/api/v1/sessions')]);

        $this->assertSame('unexpected', $answers[0]->json('error.code'));
        $this->assertSame('unexpected', $answers[1]->json('error.code'));
        $this->assertTrue($this->log->has('warning', 'The API answered a failure that is not its envelope'));
    }

    public function test_calls_sent_together_for_the_hardware_carry_its_key_and_no_token_and_never_ask_for_one(): void
    {
        $this->http->fake(['*' => Factory::response(self::health())]);
        $tokens = new FakeAccessTokens('personToken');

        $this->transport($tokens, '203.0.113.9')->withCallerKey(self::HARDWARE_KEY)
            ->sendTogether([$this->call('/api/v1/health', [], ['MH-Caller-Key' => 'anotherValue']), $this->call('/api/v1/organization')]);

        foreach ($this->sentRequests() as $sent) {
            $this->assertSame([self::HARDWARE_KEY], $sent->header('MH-Caller-Key'));
            $this->assertSame('mhk_front_secret', $sent->header('MH-Integration-Key')[0]);
            $this->assertFalse($sent->hasHeader('Authorization'));
        }
        $this->assertSame(0, $tokens->current);
    }

    public function test_calls_sent_together_with_nobody_signed_in_carry_the_key_alone_and_ask_no_renewal(): void
    {
        $this->http->fake(['*' => Factory::response(self::noCredential(), 401)]);
        $tokens = new FakeAccessTokens;

        $answers = $this->transport($tokens, '198.51.100.7')->sendTogether([$this->call('/api/v1/health'), $this->call('/api/v1/organization')]);

        $this->assertSame(401, $answers[0]->status());
        $this->assertSame(1, $tokens->current, 'The token is asked once for the round.');
        $this->assertSame(0, $tokens->notTaken);
        foreach ($this->sentRequests() as $sent) {
            $this->assertFalse($sent->hasHeader('Authorization'));
        }
    }

    public function test_after_the_sign_in_ended_in_this_request_no_call_sent_together_goes_out_as_nobody(): void
    {
        $this->http->fake(['*' => Factory::response(self::health())]);

        $answers = $this->transport(new FakeAccessTokens(SignInRefusal::Refused), '198.51.100.7')->sendTogether([$this->call('/api/v1/health'), $this->call('/api/v1/organization')]);

        foreach ($answers as $answer) {
            $this->assertSame(401, $answer->status());
            $this->assertSame('noCredential', $answer->json('error.code'));
        }
        $this->assertCount(0, $this->http->recorded());
    }

    public function test_a_person_whose_token_cannot_be_sent_now_has_every_call_sent_together_answered_unavailable_and_none_made(): void
    {
        $this->http->fake(['*' => Factory::response(self::health())]);

        $answers = $this->transport(new FakeAccessTokens(SignInRefusal::Unavailable), '198.51.100.7')->sendTogether([$this->call('/api/v1/health'), $this->call('/api/v1/organization')]);

        foreach ($answers as $answer) {
            $this->assertSame('unavailable', $answer->json('error.code'));
        }
        $this->assertCount(0, $this->http->recorded());
    }

    public function test_a_token_the_api_did_not_take_is_renewed_once_and_only_the_calls_it_refused_are_sent_again(): void
    {
        $this->http->fake(static fn (SentRequest $sent): PromiseInterface => $sent->header('Authorization') === ['Bearer newToken'] || str_ends_with($sent->url(), '/organization')
            ? Factory::response(self::health())
            : Factory::response(self::noCredential(), 401));
        $tokens = new FakeAccessTokens('staleToken', 'newToken');

        $answers = $this->transport($tokens, '198.51.100.7')->sendTogether(['health' => $this->call('/api/v1/health'), 'organization' => $this->call('/api/v1/organization'), 'sessions' => $this->call('/api/v1/sessions')]);

        $this->assertSame([200, 200, 200], array_values(array_map(static fn (Response $answer): int => $answer->status(), $answers)));
        $this->assertSame(1, $tokens->notTaken, 'One renewal for the round.');
        $this->assertFalse($tokens->wasRefused);
        $urls = array_map(static fn (SentRequest $sent): string => $sent->url(), $this->sentRequests());
        $this->assertCount(5, $urls);
        $this->assertSame(1, count(array_keys($urls, 'https://api.example/api/v1/organization', true)), 'A call answered 200 is not sent a second time.');
    }

    public function test_calls_sent_together_whose_renewed_token_is_still_not_taken_are_unavailable_and_the_sign_in_is_kept(): void
    {
        $this->http->fake(['*' => Factory::response(self::noCredential(), 401)]);
        $tokens = new FakeAccessTokens('staleToken', 'newToken');

        $answers = $this->transport($tokens, '198.51.100.7')->sendTogether([$this->call('/api/v1/health'), $this->call('/api/v1/organization')]);

        foreach ($answers as $answer) {
            $this->assertSame('unavailable', $answer->json('error.code'));
        }
        $this->assertSame(1, $tokens->notTaken);
        $this->assertFalse($tokens->wasRefused);
        $this->assertCount(4, $this->http->recorded());
        $this->assertTrue($this->log->has('warning', 'The API did not take the token and no new one settles it now, so the sign-in is kept and the call is answered as unavailable'));
    }

    public function test_calls_sent_together_whose_renewal_is_refused_keep_their_answers_and_end_the_sign_in(): void
    {
        $this->http->fake(['*' => Factory::response(self::noCredential(), 401)]);
        $tokens = new FakeAccessTokens('endedToken', SignInRefusal::Refused);

        $transport = $this->transport($tokens, '198.51.100.7');

        $answers = $transport->sendTogether([$this->call('/api/v1/health'), $this->call('/api/v1/organization')]);
        $later = $transport->sendTogether([$this->call('/api/v1/health'), $this->call('/api/v1/organization')]);

        $this->assertTrue($tokens->wasRefused);
        foreach ([...$answers, ...$later] as $answer) {
            $this->assertSame('noCredential', $answer->json('error.code'));
        }
        $this->assertCount(2, $this->http->recorded());
    }

    public function test_calls_sent_together_whose_renewal_cannot_be_had_now_are_unavailable_and_sent_once(): void
    {
        $this->http->fake(['*' => Factory::response(self::noCredential(), 401)]);
        $tokens = new FakeAccessTokens('goodToken', SignInRefusal::Unavailable);

        $answers = $this->transport($tokens, '198.51.100.7')->sendTogether([$this->call('/api/v1/health'), $this->call('/api/v1/organization')]);

        $this->assertFalse($tokens->wasRefused);
        $this->assertSame(1, $tokens->notTaken);
        foreach ($answers as $answer) {
            $this->assertSame('unavailable', $answer->json('error.code'));
        }
        $this->assertCount(2, $this->http->recorded());
    }

    public function test_calls_sent_together_past_the_requests_deadline_are_unavailable_and_none_made(): void
    {
        $this->http->fake(['*' => Factory::response(self::health())]);
        $transport = $this->transport(new FakeAccessTokens('token'), '198.51.100.7');
        $this->deadline->start();
        $this->clock->advance(self::DEADLINE_SECONDS);

        $answers = $transport->sendTogether([$this->call('/api/v1/health'), $this->call('/api/v1/organization')]);

        foreach ($answers as $answer) {
            $this->assertSame('unavailable', $answer->json('error.code'));
        }
        $this->assertCount(0, $this->http->recorded());
        $this->assertTrue($this->log->has('warning', 'The request has no time left for a call to the API, so it is not made'));
    }

    public function test_a_round_of_six_is_sent_as_one_pool_with_the_configured_concurrency(): void
    {
        $http = new class extends Factory
        {
            /** @var list<array{concurrency: ?int}> What each pool was given. */
            public array $pools = [];

            /**
             * Note what the pool is given, then send it as the factory does.
             *
             * @param  callable  $callback  What adds the pool's requests.
             * @param  int<0, max>|null  $concurrency  The most requests in flight at once.
             * @return array<array-key, mixed>
             */
            public function pool(callable $callback, ?int $concurrency = 0): array
            {
                $this->pools[] = ['concurrency' => $concurrency];

                return $this->createPendingRequest()->pool($callback, $concurrency);
            }
        };
        $http->preventStrayRequests();
        $http->fake(['*' => Factory::response(self::health())]);
        $this->http = $http;
        $calls = [];
        foreach (range(1, 6) as $number) {
            $calls[] = $this->call('/api/v1/sessions/'.$number);
        }

        $answers = $this->transport(new FakeAccessTokens('token'), '198.51.100.7')->sendTogether($calls);

        $this->assertSame([['concurrency' => self::POOL_CONCURRENCY]], $http->pools);
        $this->assertCount(6, $answers);
        $this->assertCount(6, $http->recorded());
    }

    public function test_each_call_of_a_round_takes_its_wait_as_it_is_sent_and_one_sent_past_the_deadline_is_not_made(): void
    {
        $waits = [];
        $clock = $this->clock;
        $this->http->fake(static function (SentRequest $sent, array $options) use (&$waits, $clock): PromiseInterface {
            $waits[] = $options['timeout'] ?? null;
            $clock->advance(10);

            return Factory::response(self::health());
        });
        $transport = $this->transport(new FakeAccessTokens('token'), '198.51.100.7');
        $this->deadline->start();
        $calls = [];
        foreach (range(1, 6) as $number) {
            $calls[] = $this->call('/api/v1/sessions/'.$number);
        }

        $answers = array_values($transport->sendTogether($calls));

        $this->assertSame([15.0, 15.0, 15.0, 15.0, 10.0], array_map(static fn (mixed $wait): float => round((float) $wait, 3), $waits), 'A call sent after others is given only the time left.');
        $this->assertSame(200, $answers[4]->status());
        $this->assertSame('unavailable', $answers[5]->json('error.code'));
        $this->assertCount(5, $this->http->recorded());
        $this->assertTrue($this->log->has('warning', 'The request has no time left for a call to the API, so it is not made'));
    }

    public function test_each_call_of_a_round_is_noted_as_going_out_when_the_pool_sends_it_and_one_not_sent_has_no_start(): void
    {
        $starts = $this->starts;
        $seen = [];
        $clock = $this->clock;
        $this->http->fake(static function (SentRequest $sent) use (&$seen, $starts, $clock): PromiseInterface {
            $number = (int) basename($sent->url());
            $seen[$number] = [$starts->at($number - 1) !== null, $starts->at($number) !== null];
            $clock->advance(10);

            return Factory::response(self::health());
        });
        $log = new ApiCallLog;
        $log->begin([], false, microtime(true));
        $recorder = new RecordingApiTransport($this->transport(new FakeAccessTokens('token'), '198.51.100.7'), $log, $this->starts);
        $this->starts->sent('aCallOfAnEarlierRound');
        $this->deadline->start();
        $calls = [];
        foreach (range(1, 6) as $number) {
            $calls[] = $this->call('/api/v1/sessions/'.$number);
        }

        $recorder->sendTogether($calls);

        $this->assertSame([1 => [true, false], 2 => [true, false], 3 => [true, false], 4 => [true, false], 5 => [true, false]], $seen, 'Each call is noted as it goes, and the next not before its own turn.');
        $this->assertNull($this->starts->at(5), 'The call whose turn came too late was not sent and has no start.');
        $this->assertNull($this->starts->at('aCallOfAnEarlierRound'), 'A round begins its starts again.');
        $started = array_map(static fn (ApiCallRecord $call): ?float => $call->startedMilliseconds, $log->made());
        $this->assertNull($started[5], 'The recorder gives the call not sent no start.');
        $sent = array_slice($started, 0, 5);
        $this->assertNotContains(null, $sent, 'The recorder gives each call sent its start, from the request\'s.');
        $inOrder = $sent;
        sort($inOrder);
        $this->assertSame($inOrder, $sent, 'Each call of the window starts when its turn came, in turn.');
    }

    public function test_each_call_sent_together_gets_its_own_answer_when_the_first_settles_last(): void
    {
        // In place of the network: the first call's answer is made from the second's, so it comes after it.
        $settled = [];
        $answer = static fn (string $which): PsrResponse => new PsrResponse(200, ['Content-Type' => 'application/json'], '{"which":"'.$which.'"}');
        $second = new FulfilledPromise($answer('second'));
        $this->http->globalMiddleware(static function () use (&$settled, $second, $answer): \Closure {
            return static function (RequestInterface $request) use (&$settled, $second, $answer): PromiseInterface {
                $which = $request->getUri()->getPath() === '/api/v1/health' ? 'first' : 'second';
                $promise = $which === 'second' ? $second : $second->then(static fn (): PsrResponse => $answer('first'));

                return $promise->then(static function (PsrResponse $response) use (&$settled, $which): PsrResponse {
                    $settled[] = $which;

                    return $response;
                });
            };
        });

        $answers = $this->transport(new FakeAccessTokens('token'), '198.51.100.7')->sendTogether(['first' => $this->call('/api/v1/health'), 'second' => $this->call('/api/v1/organization')]);

        $this->assertSame(['second', 'first'], $settled, 'The first call settled last.');
        $this->assertSame(['first', 'second'], array_keys($answers));
        $this->assertSame('first', $answers['first']->json('which'));
        $this->assertSame('second', $answers['second']->json('which'));
    }

    public function test_a_call_marked_first_party_is_never_sent_with_others(): void
    {
        $this->http->fake(['*' => Factory::response(self::health())]);

        try {
            $this->transport(new FakeAccessTokens('token'), '198.51.100.7')->sendTogether([$this->call('/api/v1/health'), $this->call('/api/v1/signInSecurity', [], [HttpApiTransport::FIRST_PARTY_MARKER => '1'])]);
            $this->fail('A call marked first-party is refused.');
        } catch (\LogicException) {
            $this->assertCount(0, $this->http->recorded());
        }
    }

    public function test_a_call_sent_together_that_cannot_be_sent_is_malformed_and_the_others_go(): void
    {
        $this->http->fake(['*' => Factory::response(self::health())]);

        $answers = $this->transport(new FakeAccessTokens('token'), '198.51.100.7')->sendTogether([$this->call('/api/v1/health', [], ['If-None-Match' => "bad\nvalue"]), $this->call('/api/v1/organization')]);

        $this->assertSame('invalidArgument', $answers[0]->json('error.code'));
        $this->assertSame(200, $answers[1]->status());
        $this->assertSame('https://api.example/api/v1/organization', $this->onlySent()->url());
    }

    public function test_what_is_sent_is_left_out_of_a_trace(): void
    {
        foreach ([['send', 'body'], ['attempt', 'body'], ['attempt', 'token'], ['built', 'body'], ['built', 'token'], ['round', 'token'], ['ownHeaders', 'token'], ['withCallerKey', 'key'], ['__construct', 'callerKey']] as [$method, $parameter]) {
            $found = array_values(array_filter((new \ReflectionMethod(HttpApiTransport::class, $method))->getParameters(), static fn (\ReflectionParameter $one): bool => $one->getName() === $parameter));
            $this->assertCount(1, $found);
            $this->assertNotEmpty($found[0]->getAttributes(\SensitiveParameter::class), "{$method}'s {$parameter} is marked sensitive.");
        }
    }

    #[\Override]
    protected function setUp(): void
    {
        $this->http = new Factory;
        $this->http->preventStrayRequests();
        $this->log = new MemoryLogger;
        $this->clock = new FixedClock(CarbonImmutable::now('UTC'));
        $this->deadline = new RequestDeadline($this->clock, new Repository(new Dispatcher), self::DEADLINE_SECONDS);
        $this->handle = new BrowserHandle;
        $this->starts = new ApiCallStarts;
    }

    /**
     * The API's answer for a call with no credential it takes.
     *
     * @return array<string, mixed>
     */
    private static function noCredential(): array
    {
        return ['error' => ['code' => 'noCredential', 'message' => 'Sign in.', 'devMessage' => 'No credential this API takes.', 'fields' => []]];
    }

    /**
     * The transport over the faked client, for a request from one address.
     *
     * @param  FakeAccessTokens  $tokens  The person's token.
     * @param  string  $connectionAddress  Where the request to the frontend came from.
     * @param  string  $requestUrl  The address of the request to the frontend, as the browser used it.
     * @param  ?string  $device  What the browser says it is; null for nothing.
     * @param  string  $frontendOrigins  The frontend's own addresses, as MH_FRONTEND_ORIGINS lists them.
     */
    private function transport(
        FakeAccessTokens $tokens,
        string $connectionAddress,
        string $requestUrl = '/',
        ?string $device = null,
        string $frontendOrigins = 'https://members.example.org, https://frontend.example:8443',
    ): HttpApiTransport {
        $server = ['REMOTE_ADDR' => $connectionAddress, 'HTTP_USER_AGENT' => $device ?? ''];

        return $this->transportFor(Request::create($requestUrl, 'GET', [], [], [], $server), $tokens, $frontendOrigins);
    }

    /**
     * The transport over the faked client, for a request as given.
     *
     * @param  Request  $request  The request the calls serve.
     * @param  FakeAccessTokens  $tokens  The signed-in person's token.
     * @param  string  $frontendOrigins  The frontend's own addresses.
     */
    private function transportFor(Request $request, FakeAccessTokens $tokens, string $frontendOrigins = 'https://members.example.org'): HttpApiTransport
    {
        $context = new Repository(new Dispatcher);
        $context->add(TraceRequest::CONTEXT_KEY, 'requestId123');
        $wiring = new FrontendWiring('https://api.example/', 'mhk_front_secret', 'client', 'secret', 'https://source.example', '', '', $frontendOrigins);

        return new HttpApiTransport(
            $this->http,
            $wiring,
            $tokens,
            new CallerAddress(''),
            $request,
            $context,
            $this->log,
            $this->deadline,
            self::WRITE_WAIT_SECONDS,
            $this->handle,
            $this->starts,
            self::POOL_CONCURRENCY,
        );
    }

    /**
     * The API's answer to a read of its health.
     *
     * @return array<string, mixed>
     */
    private static function health(): array
    {
        return ['etag' => '"r3a9c1e5b7d2f4a6c8e0b1d3f5a7c9e2b"', 'status' => 'ok', 'checks' => []];
    }

    /**
     * A read waiting to be sent with others, whose answer is read as it came.
     *
     * @param  string  $path  The path.
     * @param  array<string, string>  $query  The query's fields.
     * @param  array<string, string>  $headers  The operation's headers.
     * @return PendingCall<Response>
     */
    private function call(string $path, array $query = [], array $headers = []): PendingCall
    {
        return new PendingCall('readHealth', $path, $query, $headers, static fn (Response $response): Response => $response, new ApiPool(new FakeApiTransport));
    }

    /**
     * Every request sent, in the order the fake saw them.
     *
     * @return list<SentRequest>
     */
    private function sentRequests(): array
    {
        return array_values($this->http->recorded()->map(static fn (array $pair): SentRequest => $pair[0])->all());
    }

    /**
     * The one request sent.
     */
    private function onlySent(): SentRequest
    {
        $recorded = $this->http->recorded();
        $this->assertCount(1, $recorded);
        $first = $recorded->first();
        $this->assertIsArray($first);

        return $first[0];
    }
}
