<?php

declare(strict_types=1);

namespace Tests\Unit\Services\SignIn;

use App\Enums\SignInRefusal;
use App\Http\Middleware\TraceRequest;
use App\Services\SignIn\OAuthAuthorizationServer;
use App\Support\FrontendWiring;
use App\Support\SignIn\PendingSignIn;
use App\Support\SignIn\TokenGrant;
use Carbon\CarbonImmutable;
use Illuminate\Events\Dispatcher;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request as SentRequest;
use Illuminate\Log\Context\Repository;
use PHPUnit\Framework\TestCase;
use Tests\Support\FixedClock;
use Tests\Support\MemoryLogger;

final class OAuthAuthorizationServerTest extends TestCase
{
    private Factory $http;

    private MemoryLogger $log;

    private FixedClock $clock;

    public function test_the_authorization_address_carries_the_standards_values_on_the_browsers_address(): void
    {
        $pending = new PendingSignIn('dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk', 'theState', '/portal');

        $address = $this->server()->authorizationAddress($pending, 'https://frontend.example/signIn/return');

        $this->assertStringStartsWith('https://signin.example/oauth/authorize?', $address);
        parse_str((string) parse_url($address, PHP_URL_QUERY), $query);
        $this->assertSame([
            'response_type' => 'code',
            'client_id' => 'frontendClient',
            'redirect_uri' => 'https://frontend.example/signIn/return',
            'code_challenge' => 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM',
            'code_challenge_method' => 'S256',
            'state' => 'theState',
            'scope' => 'everything',
        ], $query);
        $this->assertStringNotContainsString('dBjftJeZ4CVP', $address, 'The secret itself never goes to the browser.');
    }

    public function test_a_code_is_exchanged_at_the_token_address_with_the_secret_and_the_clients_credentials(): void
    {
        $this->http->fake(['https://api.example/oauth/token' => Factory::response(['token_type' => 'Bearer', 'expires_in' => 600, 'access_token' => 'access1', 'refresh_token' => 'refresh1'])]);

        $grant = $this->server()->exchange('theCode', 'theVerifier', 'https://frontend.example/signIn/return');

        $this->assertInstanceOf(TokenGrant::class, $grant);
        $this->assertSame('access1', $grant->accessToken);
        $this->assertSame($this->clock->now()->getTimestamp() + 600, $grant->expiresAt);
        $sent = $this->onlySent();
        $this->assertSame('POST', $sent->method());
        $this->assertSame('application/x-www-form-urlencoded', $sent->header('Content-Type')[0]);
        $this->assertSame([
            'grant_type' => 'authorization_code',
            'code' => 'theCode',
            'redirect_uri' => 'https://frontend.example/signIn/return',
            'code_verifier' => 'theVerifier',
            'client_id' => 'frontendClient',
            'client_secret' => 'clientSecret',
        ], $sent->data());
        $this->assertFalse($sent->hasHeader('MH-Integration-Key'), "The frontend's key is not shown at the token address.");
        $this->assertSame('requestId123', $sent->header('MH-Request-Id')[0]);
    }

    public function test_a_renewal_sends_the_renewal_value_with_the_clients_credentials(): void
    {
        $this->http->fake(['*' => Factory::response(['token_type' => 'Bearer', 'expires_in' => 600, 'access_token' => 'access2', 'refresh_token' => 'refresh2'])]);

        $grant = $this->server()->renew('refresh1');

        $this->assertInstanceOf(TokenGrant::class, $grant);
        $this->assertSame('refresh2', $grant->refreshToken);
        $this->assertSame(['grant_type' => 'refresh_token', 'refresh_token' => 'refresh1', 'client_id' => 'frontendClient', 'client_secret' => 'clientSecret'], $this->onlySent()->data());
    }

    public function test_oauths_refusal_is_refused_and_logged_without_any_secret(): void
    {
        $this->http->fake(['*' => Factory::response(['error' => 'invalid_grant', 'error_description' => 'The code has been used.'], 400)]);

        $this->assertSame(SignInRefusal::Refused, $this->server()->exchange('usedCode', 'theVerifier', 'https://frontend.example/signIn/return'));
        $this->assertTrue($this->log->has('info', 'The token address refused'));
        $this->assertStringNotContainsString('usedCode', (string) json_encode($this->log->entries()));
        $this->assertStringNotContainsString('clientSecret', (string) json_encode($this->log->entries()));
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

        $this->assertSame(SignInRefusal::Unavailable, $this->server()->exchange('code', 'verifier', 'https://frontend.example/signIn/return'));
        $this->assertTrue($this->log->has('warning', 'The token address could not be reached'));
    }

    #[\Override]
    protected function setUp(): void
    {
        $this->http = new Factory;
        $this->http->preventStrayRequests();
        $this->log = new MemoryLogger;
        $this->clock = new FixedClock(CarbonImmutable::now('UTC'));
    }

    /**
     * The server over the faked client.
     */
    private function server(): OAuthAuthorizationServer
    {
        $context = new Repository(new Dispatcher);
        $context->add(TraceRequest::CONTEXT_KEY, 'requestId123');

        return new OAuthAuthorizationServer(
            $this->http,
            new FrontendWiring('https://api.example', 'https://signin.example/', 'mhk_front_secret', 'frontendClient', 'clientSecret', 'https://source.example', ''),
            $this->clock,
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
