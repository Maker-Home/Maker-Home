<?php

declare(strict_types=1);

namespace Tests\Unit\Services\SignIn;

use App\Enums\SignInRefusal;
use App\Http\Middleware\TraceRequest;
use App\Services\Api\ApiCallLog;
use App\Services\Api\CallerAddress;
use App\Services\Api\RequestDeadline;
use App\Services\SignIn\OAuthAuthorizationServer;
use App\Support\FrontendWiring;
use App\Support\SignIn\TokenGrant;
use Carbon\CarbonImmutable;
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
use Tests\Support\FixedClock;
use Tests\Support\MemoryLogger;

/**
 * The exchange of a code and the renewal of a token at the token address, with the client's credentials, and how each
 * refusal, limit, failure and redirect of the address is answered and logged without any secret (API-13, API-14).
 */
final class OAuthAuthorizationServerTest extends TestCase
{
    private Factory $http;

    private MemoryLogger $log;

    private FixedClock $clock;

    private RequestDeadline $deadline;

    private ApiCallLog $calls;

    /** How long the request's calls may take, in seconds. */
    private const int DEADLINE_SECONDS = 50;

    /** How long a call to the token address may wait, in seconds. */
    private const int WAIT_SECONDS = 35;

    public function test_a_code_is_exchanged_at_the_token_address_with_the_secret_and_the_clients_credentials(): void
    {
        $this->http->fake(['https://api.example/oauth/token' => Factory::response(['token_type' => 'Bearer', 'expires_in' => 600, 'access_token' => 'access1', 'refresh_token' => 'refresh1'])]);

        $grant = $this->server()->exchange('theCode', 'theVerifier', 'https://frontend.example/sign-in/return');

        $this->assertInstanceOf(TokenGrant::class, $grant);
        $this->assertSame('access1', $grant->accessToken);
        $this->assertSame($this->clock->now()->getTimestamp() + 600, $grant->expiresAt);
        $sent = $this->onlySent();
        $this->assertSame('POST', $sent->method());
        $this->assertSame('application/x-www-form-urlencoded', $sent->header('Content-Type')[0]);
        $this->assertSame([
            'grant_type' => 'authorization_code',
            'code' => 'theCode',
            'redirect_uri' => 'https://frontend.example/sign-in/return',
            'code_verifier' => 'theVerifier',
            'client_id' => 'frontendClient',
            'client_secret' => 'clientSecret',
        ], $sent->data());
        $this->assertSame(['mhk_frontKeyId0001_'.str_repeat('s', 32)], $sent->header('MH-Integration-Key'), "The frontend's key is presented at the token address too (R109).");
        $this->assertSame(['203.0.113.7'], $sent->header('MH-Caller-Address'), "The browser's address is stated, so the limit is counted for it.");
        $this->assertSame('requestId123', $sent->header('MH-Request-Id')[0]);
    }

    public function test_a_renewal_sends_the_renewal_value_with_the_clients_credentials(): void
    {
        $this->http->fake(['*' => Factory::response(['token_type' => 'Bearer', 'expires_in' => 600, 'access_token' => 'access2', 'refresh_token' => 'refresh2'])]);

        $grant = $this->server()->renew('refresh1');

        $this->assertInstanceOf(TokenGrant::class, $grant);
        $this->assertSame('refresh2', $grant->refreshToken);
        $sent = $this->onlySent();
        $this->assertSame(['grant_type' => 'refresh_token', 'refresh_token' => 'refresh1', 'client_id' => 'frontendClient', 'client_secret' => 'clientSecret'], $sent->data());
        $this->assertSame(['mhk_frontKeyId0001_'.str_repeat('s', 32)], $sent->header('MH-Integration-Key'));
        $this->assertSame(['203.0.113.7'], $sent->header('MH-Caller-Address'));
    }

    public function test_a_renewal_is_recorded_as_a_call_of_its_own_and_the_exchange_of_a_code_is_not(): void
    {
        $this->http->fake(['*' => Factory::response(
            ['token_type' => 'Bearer', 'expires_in' => 600, 'access_token' => 'accessTokenValue', 'refresh_token' => 'newRefreshValue'],
            200,
            ['MH-Request-Id' => 'requestId123', 'Server-Timing' => 'boot;dur=4.0, app;dur=6.0, db;dur=1.5;desc="3 statements"'],
        )]);

        $this->server()->exchange('theCode', 'theVerifier', 'https://frontend.example/sign-in/return');
        $this->assertSame(0, $this->calls->madeCount(), 'The sign-in\'s own fetch of a token is not listed.');

        $this->server()->renew('oldRefreshValue');

        $made = $this->calls->made();
        $this->assertCount(1, $made);
        $call = $made[0];
        $this->assertSame('renewToken', $call->operation);
        $this->assertSame('POST', $call->method);
        $this->assertSame('/oauth/token', $call->path);
        $this->assertSame([], $call->queryNames);
        $this->assertSame(200, $call->status);
        $this->assertNull($call->refusalCode);
        $this->assertSame('requestId123', $call->requestId);
        $this->assertSame(10.0, $call->serverMilliseconds);
        $this->assertNotNull($call->startedMilliseconds);
        $this->assertNotNull($call->keptId);
        $kept = (string) json_encode($this->calls->kept());
        foreach (['oldRefreshValue', 'clientSecret', 'accessTokenValue', 'newRefreshValue'] as $secret) {
            $this->assertStringNotContainsString($secret, $kept, 'Nothing secret of the renewal is kept to be opened.');
        }
        $this->assertStringContainsString('refresh_token=hidden', $kept);
        $this->assertStringContainsString('client_secret=hidden', $kept);
    }

    public function test_a_renewal_that_is_not_answered_is_recorded_as_failed(): void
    {
        $this->http->fake(static function (): never {
            throw new ConnectionException('Connection refused');
        });

        $this->server()->renew('refresh1');

        $made = $this->calls->made();
        $this->assertCount(1, $made);
        $this->assertSame(0, $made[0]->status);
        $this->assertTrue($made[0]->failed());
        $this->assertNull($made[0]->serverMilliseconds);
        $this->assertNull($made[0]->keptId);
    }

    public function test_a_browser_whose_address_is_no_network_address_is_stated_by_nobody(): void
    {
        $this->http->fake(['*' => Factory::response(['token_type' => 'Bearer', 'expires_in' => 600, 'access_token' => 'access2', 'refresh_token' => 'refresh2'])]);

        $this->server('unix:')->renew('refresh1');

        $sent = $this->onlySent();
        $this->assertSame(['mhk_frontKeyId0001_'.str_repeat('s', 32)], $sent->header('MH-Integration-Key'));
        $this->assertFalse($sent->hasHeader('MH-Caller-Address'));
    }

    public function test_the_servers_limit_is_over_limit_and_not_a_refusal(): void
    {
        $this->http->fake(['*' => Factory::response(['error' => 'slow_down', 'error_description' => 'Too many calls.'], 429, ['Retry-After' => '31'])]);

        $this->assertSame(SignInRefusal::OverLimit, $this->server()->renew('refresh1'));
        $this->assertTrue($this->log->has('warning', 'The token address is over its limit for this browser'));
        $this->assertStringNotContainsString('refresh1', (string) json_encode($this->log->entries()));
    }

    public function test_oauths_refusal_is_refused_and_logged_without_any_secret(): void
    {
        $this->http->fake(['*' => Factory::response(['error' => 'invalid_grant', 'error_description' => 'The code has been used.'], 400)]);

        $this->assertSame(SignInRefusal::Refused, $this->server()->exchange('usedCode', 'theVerifier', 'https://frontend.example/sign-in/return'));
        $this->assertTrue($this->log->has('info', 'The token address refused'));
        $this->assertStringNotContainsString('usedCode', (string) json_encode($this->log->entries()));
        $this->assertStringNotContainsString('clientSecret', (string) json_encode($this->log->entries()));
    }

    public function test_an_oauth_error_that_is_not_about_the_grant_or_the_client_is_unavailable_and_ends_nothing(): void
    {
        foreach ([[400, 'invalid_request'], [400, 'temporarily_unavailable'], [503, 'temporarily_unavailable'], [400, 'slow_down'], [403, 'access_denied']] as [$status, $error]) {
            $this->http = new Factory;
            $this->http->preventStrayRequests();
            $this->http->fake(['*' => Factory::response(['error' => $error], $status)]);

            $this->assertSame(SignInRefusal::Unavailable, $this->server()->renew('refresh1'), $error.' with status '.$status.' signs nobody out.');
        }
    }

    public function test_a_refusal_of_the_frontends_own_credentials_is_unavailable_and_logged_as_an_error(): void
    {
        $this->http->fake(['*' => Factory::response(['error' => 'invalid_client', 'error_description' => 'Client authentication failed'], 401)]);

        $this->assertSame(SignInRefusal::Unavailable, $this->server()->renew('refresh1'));
        $this->assertTrue($this->log->has('error', 'The token address refused the frontend\'s own credentials: its client id and secret, or its integration key, are not the server\'s live ones'));
        $logged = (string) json_encode($this->log->entries());
        $this->assertStringNotContainsString('refresh1', $logged);
        $this->assertStringContainsString('"keyId":"frontKeyId0001"', $logged);
        $this->assertStringContainsString('"clientId":"frontendClient"', $logged);
        $this->assertStringNotContainsString(str_repeat('s', 32), $logged);
        $this->assertStringNotContainsString('clientSecret', $logged);
    }

    public function test_the_token_address_is_given_its_whole_wait_and_is_not_asked_once_the_request_has_less_left(): void
    {
        $waits = [];
        $this->http->fake(static function (SentRequest $sent, array $options) use (&$waits): PromiseInterface {
            $waits[] = $options['timeout'] ?? null;

            return Factory::response(['token_type' => 'Bearer', 'expires_in' => 900, 'access_token' => 'access', 'refresh_token' => 'refresh2']);
        });
        $server = $this->server();
        $this->deadline->start();

        $this->assertInstanceOf(TokenGrant::class, $server->renew('refresh1'));
        $this->clock->advance(self::DEADLINE_SECONDS - self::WAIT_SECONDS + 1);
        $this->assertSame(SignInRefusal::Unavailable, $server->renew('refresh2'));

        $this->assertSame([self::WAIT_SECONDS], $waits);
        $this->assertTrue($this->log->has('warning', 'The request has too little time left to wait for the token address, so it is not asked'));
    }

    public function test_a_failure_of_the_server_is_unavailable(): void
    {
        $this->http->fake(['*' => Factory::response('<html>down</html>', 500)]);

        $this->assertSame(SignInRefusal::Unavailable, $this->server()->renew('refresh1'));
        $this->assertTrue($this->log->has('warning', 'The token address failed'));
    }

    public function test_a_redirect_from_the_token_address_is_not_followed_and_is_unavailable(): void
    {
        $this->http->fake([
            'https://api.example/*' => Factory::response('', 307, ['Location' => 'https://elsewhere.example/oauth/token']),
            'https://elsewhere.example/*' => Factory::response(['token_type' => 'Bearer', 'expires_in' => 600, 'access_token' => 'access', 'refresh_token' => 'refresh']),
        ]);

        $this->assertSame(SignInRefusal::Unavailable, $this->server()->renew('refresh1'));
        $this->assertSame('https://api.example/oauth/token', $this->onlySent()->url());
        $this->assertTrue($this->log->has('warning', 'The token address answered a redirect, which is not followed'));
        $this->assertSame(307, $this->log->entries()[0]['context']['status'] ?? null);
    }

    public function test_an_answer_that_is_not_a_token_is_unavailable(): void
    {
        $this->http->fake(['*' => Factory::response(['token_type' => 'Bearer', 'access_token' => 'access'])]);

        $this->assertSame(SignInRefusal::Unavailable, $this->server()->renew('refresh1'));
        $this->assertTrue($this->log->has('warning', 'The token address answered something that is not a token'));
    }

    public function test_a_token_address_that_cannot_be_reached_is_unavailable(): void
    {
        $this->http->fake(static function (): never {
            throw new ConnectionException('Connection refused');
        });

        $this->assertSame(SignInRefusal::Unavailable, $this->server()->exchange('code', 'verifier', 'https://frontend.example/sign-in/return'));
        $this->assertTrue($this->log->has('warning', 'The token address could not be reached'));
    }

    public function test_a_token_answer_cut_off_after_its_error_status_is_unavailable(): void
    {
        $this->http->fake(static function (): never {
            throw new RequestException(new Response(new PsrResponse(502, [], 'partial')));
        });

        $this->assertSame(SignInRefusal::Unavailable, $this->server()->renew('refresh1'));
        $this->assertTrue($this->log->has('warning', 'The token address failed'));
    }

    #[\Override]
    protected function setUp(): void
    {
        $this->http = new Factory;
        $this->http->preventStrayRequests();
        $this->log = new MemoryLogger;
        $this->clock = new FixedClock(CarbonImmutable::now('UTC'));
        $this->deadline = new RequestDeadline($this->clock, new Repository(new Dispatcher), self::DEADLINE_SECONDS);
        $this->calls = new ApiCallLog;
        $this->calls->begin([], true, microtime(true));
    }

    /**
     * The server over the faked client, serving a browser's request.
     *
     * @param  string  $browserAddress  The address the browser's request came from.
     */
    private function server(string $browserAddress = '203.0.113.7'): OAuthAuthorizationServer
    {
        $context = new Repository(new Dispatcher);
        $context->add(TraceRequest::CONTEXT_KEY, 'requestId123');

        return new OAuthAuthorizationServer(
            $this->http,
            new FrontendWiring('https://api.example', 'mhk_frontKeyId0001_'.str_repeat('s', 32), 'frontendClient', 'clientSecret', 'https://source.example', ''),
            $this->clock,
            $context,
            $this->log,
            new CallerAddress(''),
            Request::create('/sign-in/return', 'GET', [], [], [], ['REMOTE_ADDR' => $browserAddress]),
            $this->deadline,
            self::WAIT_SECONDS,
            $this->calls,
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
