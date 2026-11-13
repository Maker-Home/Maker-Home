<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Api;

use App\ApiClient\ApiClient;
use App\ApiClient\Health;
use App\ApiClient\Refusal;
use App\Http\Middleware\TraceRequest;
use App\Services\Api\CallerAddress;
use App\Services\Api\HttpApiTransport;
use App\Support\FrontendWiring;
use Illuminate\Events\Dispatcher;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request as SentRequest;
use Illuminate\Http\Request;
use Illuminate\Log\Context\Repository;
use PHPUnit\Framework\TestCase;
use Tests\Support\FakeAccessTokens;
use Tests\Support\MemoryLogger;

final class HttpApiTransportTest extends TestCase
{
    private Factory $http;

    private MemoryLogger $log;

    public function test_a_call_carries_the_key_the_token_the_persons_address_and_the_request_id(): void
    {
        $this->http->fake(['https://api.example/api/v1/health' => Factory::response(['status' => 'ok', 'checks' => []])]);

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
        $this->http->fake(['*' => Factory::response(['status' => 'ok', 'checks' => []])]);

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
        $this->http->fake(['*' => Factory::response(['status' => 'ok', 'checks' => []])]);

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
            'https://elsewhere.example/*' => Factory::response(['status' => 'ok', 'checks' => []]),
        ]);

        $answer = (new ApiClient($this->transport(new FakeAccessTokens('token'), '198.51.100.7')))->readHealth();

        $this->assertInstanceOf(Refusal::class, $answer);
        $this->assertSame('unexpected', $answer->error->code);
        $this->assertSame('https://api.example/api/v1/health', $this->onlySent()->url());
        $this->assertTrue($this->log->has('warning', 'The API answered a redirect, which is not followed'));
    }

    public function test_no_credential_for_a_call_made_with_a_token_ends_the_sign_in_here(): void
    {
        $this->http->fake(['*' => Factory::response(['error' => ['code' => 'noCredential', 'message' => 'Sign in.', 'devMessage' => 'The token has ended.', 'fields' => []]], 401)]);
        $tokens = new FakeAccessTokens('endedToken');

        $this->transport($tokens, '198.51.100.7')->send('GET', '/api/v1/tokens/current', [], null, []);

        $this->assertTrue($tokens->wasRefused);
    }

    public function test_no_credential_for_a_call_made_without_a_token_ends_nothing(): void
    {
        $this->http->fake(['*' => Factory::response(['error' => ['code' => 'noCredential', 'message' => 'Sign in.', 'devMessage' => 'Sign in first.', 'fields' => []]], 401)]);
        $tokens = new FakeAccessTokens;

        $this->transport($tokens, '198.51.100.7')->send('GET', '/api/v1/tokens/current', [], null, []);

        $this->assertFalse($tokens->wasRefused);
    }

    public function test_a_successful_answer_is_read_by_the_client(): void
    {
        $this->http->fake(['*' => Factory::response(['status' => 'ok', 'checks' => []])]);

        $this->assertInstanceOf(Health::class, (new ApiClient($this->transport(new FakeAccessTokens, '198.51.100.7')))->readHealth());
    }

    #[\Override]
    protected function setUp(): void
    {
        $this->http = new Factory;
        $this->http->preventStrayRequests();
        $this->log = new MemoryLogger;
    }

    /**
     * The transport over the faked client, for a request from one address.
     *
     * @param  FakeAccessTokens  $tokens  The person's token.
     * @param  string  $connectionAddress  Where the request to the frontend came from.
     */
    private function transport(FakeAccessTokens $tokens, string $connectionAddress): HttpApiTransport
    {
        $context = new Repository(new Dispatcher);
        $context->add(TraceRequest::CONTEXT_KEY, 'requestId123');
        $wiring = new FrontendWiring('https://api.example/', 'https://signin.example', 'mhk_front_secret', 'client', 'secret', 'https://source.example', '');

        return new HttpApiTransport(
            $this->http,
            $wiring,
            $tokens,
            new CallerAddress(''),
            Request::create('/', 'GET', [], [], [], ['REMOTE_ADDR' => $connectionAddress]),
            $context,
            $this->log,
        );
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
