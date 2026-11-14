<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\ApiClient\ApiClient;
use App\ApiClient\Health;
use App\ApiClient\Refusal;
use App\Services\SignIn\SessionSignInStore;
use App\Support\SignIn\TokenGrant;
use Illuminate\Cache\CacheManager;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Http\Client\Request as SentRequest;
use Illuminate\Session\SessionManager;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * The sign-in round trip through the whole application, with the server's token address faked
 * (docs/design.md API-14, SEC-19): start, the return, renewal and sign out, and each refusal.
 */
final class SignInRoundTripTest extends TestCase
{
    private const string TOKEN_ADDRESS = 'https://api.mh.test/oauth/token';

    public function test_starting_sends_the_browser_to_the_authorization_address_with_a_challenge_and_a_state(): void
    {
        $location = (string) $this->get('/signIn?returnTo=/admin')->assertRedirect()->headers->get('Location');

        $this->assertStringStartsWith('https://signin.mh.test/oauth/authorize?', $location);
        $query = $this->queryOf($location);
        $this->assertSame('code', $query['response_type']);
        $this->assertSame(getenv('MH_CLIENT_ID'), $query['client_id']);
        $this->assertSame('http://localhost/signIn/return', $query['redirect_uri']);
        $this->assertSame('S256', $query['code_challenge_method']);
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $query['code_challenge']);
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $query['state']);
        $this->assertSame('everything', $query['scope']);
        $this->assertSame([], Http::recorded()->all(), 'Nothing is called before the browser comes back.');
    }

    public function test_the_return_exchanges_the_code_and_signs_the_person_in_under_a_new_session_id(): void
    {
        Http::fake([self::TOKEN_ADDRESS => Http::response(['token_type' => 'Bearer', 'expires_in' => 600, 'access_token' => 'personToken', 'refresh_token' => 'renewalValue']), 'https://api.mh.test/api/v1/*' => Http::response(['error' => ['code' => 'permissionMissing', 'message' => 'You may not do that.', 'devMessage' => 'Not held.', 'fields' => new \stdClass]], 403)]);
        $start = $this->get('/signIn?returnTo=/admin');
        $query = $this->queryOf((string) $start->headers->get('Location'));
        $before = $this->sessionId($start);

        $return = $this->withCookie('__Host-mhSession', $before)->get('/signIn/return?code=theCode&state='.$query['state']);

        $return->assertRedirect('/admin');
        $this->assertNotSame($before, $this->sessionId($return), 'The session id is replaced at sign-in.');
        $return->assertHeader('Cache-Control', 'no-store, private');
        $this->assertSame('personToken', $this->app->make(SessionSignInStore::class)->grant()?->accessToken);
        self::assertTheOneCookieNamesASession($return);
        Http::assertSent(static function (SentRequest $request): bool {
            return $request->url() === self::TOKEN_ADDRESS
                && $request['grant_type'] === 'authorization_code'
                && $request['code'] === 'theCode'
                && $request['redirect_uri'] === 'http://localhost/signIn/return'
                && is_string($request['code_verifier']) && strlen($request['code_verifier']) === 43
                && $request['client_secret'] === getenv('MH_CLIENT_SECRET')
                && $request->header('MH-Integration-Key') === [(string) getenv('MH_FRONTEND_KEY')]
                && $request->header('MH-Caller-Address') === ['127.0.0.1'];
        });
        $this->get('/portal')->assertOk();
    }

    public function test_a_return_the_servers_limit_holds_back_is_a_plain_page_with_its_status_and_signs_nobody_in(): void
    {
        Http::fake([self::TOKEN_ADDRESS => Http::response(['error' => 'slow_down', 'error_description' => 'Too many calls.'], 429, ['Retry-After' => '30'])]);
        $state = $this->queryOf((string) $this->get('/signIn')->headers->get('Location'))['state'];

        $this->get('/signIn/return?code=theCode&state='.$state)->assertStatus(429)->assertSee('data-refusal="overLimit"', false)->assertSee('Wait a minute');
        $this->get('/portal')->assertRedirect();
    }

    public function test_a_renewal_the_servers_limit_holds_back_keeps_the_person_signed_in_with_the_token_they_have(): void
    {
        Http::fake([
            self::TOKEN_ADDRESS => Http::response(['error' => 'slow_down', 'error_description' => 'Too many calls.'], 429, ['Retry-After' => '30']),
            'https://api.mh.test/api/v1/health' => Http::response(['status' => 'ok', 'checks' => []]),
        ]);
        $this->withSession([SessionSignInStore::GRANT => (new TokenGrant('oldToken', 'oldRenewal', time() + 5))->toArray()]);
        $this->app->make('session.store')->start();

        $this->assertInstanceOf(Health::class, $this->app->make(ApiClient::class)->readHealth());

        Http::assertSent(static fn (SentRequest $request): bool => str_ends_with($request->url(), '/api/v1/health')
            && $request->header('Authorization') === ['Bearer oldToken']);
        $this->assertSame('oldRenewal', $this->app->make(SessionSignInStore::class)->grant()?->refreshToken, 'A renewal held back by the limit signs nobody out.');
    }

    public function test_a_renewal_refused_for_the_frontends_own_credentials_keeps_the_person_signed_in(): void
    {
        Http::fake([
            self::TOKEN_ADDRESS => Http::response(['error' => 'invalid_client', 'error_description' => 'Client authentication failed'], 401),
            'https://api.mh.test/api/v1/health' => Http::response(['status' => 'ok', 'checks' => []]),
        ]);
        $this->withSession([SessionSignInStore::GRANT => (new TokenGrant('oldToken', 'oldRenewal', time() + 5))->toArray()]);
        $this->app->make('session.store')->start();

        $this->assertInstanceOf(Health::class, $this->app->make(ApiClient::class)->readHealth());

        $this->assertSame('oldRenewal', $this->app->make(SessionSignInStore::class)->grant()?->refreshToken, 'A refusal of the frontend\'s own credentials signs nobody out.');
    }

    public function test_the_frontends_own_key_refused_beside_a_good_token_keeps_the_person_signed_in_and_is_unavailable(): void
    {
        Http::fake([
            self::TOKEN_ADDRESS => Http::response(['error' => 'invalid_client', 'error_description' => 'Client authentication failed'], 401),
            'https://api.mh.test/api/v1/health' => Http::response(['error' => ['code' => 'noCredential', 'message' => 'Sign in.', 'devMessage' => 'No credential this API takes.', 'fields' => []]], 401),
        ]);
        $this->withSession([SessionSignInStore::GRANT => (new TokenGrant('goodToken', 'goodRenewal', time() + 600))->toArray()]);
        $this->app->make('session.store')->start();

        $answer = $this->app->make(ApiClient::class)->readHealth();

        $this->assertInstanceOf(Refusal::class, $answer);
        $this->assertSame('unavailable', $answer->error->code);
        $this->assertSame('goodRenewal', $this->app->make(SessionSignInStore::class)->grant()?->refreshToken, 'The person is still signed in.');
        Http::assertSentCount(2);
    }

    public function test_a_renewal_held_back_is_asked_once_a_request_and_after_the_tokens_end_nothing_is_sent_as_nobody(): void
    {
        Http::fake([
            self::TOKEN_ADDRESS => Http::response(['error' => 'slow_down', 'error_description' => 'Too many calls.'], 429, ['Retry-After' => '30']),
            'https://api.mh.test/api/v1/health' => Http::response(['status' => 'ok', 'checks' => []]),
        ]);
        $this->withSession([SessionSignInStore::GRANT => (new TokenGrant('oldToken', 'oldRenewal', time() + 5))->toArray()]);
        $this->app->make('session.store')->start();
        $api = $this->app->make(ApiClient::class);

        $first = $api->readHealth();
        $second = $api->readHealth();
        $this->assertInstanceOf(Health::class, $first);
        $this->assertInstanceOf(Health::class, $second);
        $this->assertCount(1, Http::recorded(static fn (SentRequest $request): bool => $request->url() === self::TOKEN_ADDRESS), 'One request asks the token address once.');

        $this->travel(10)->seconds();
        $late = $api->readHealth();

        $this->assertInstanceOf(Refusal::class, $late);
        $this->assertSame('unavailable', $late->error->code);
        $this->assertCount(2, Http::recorded(static fn (SentRequest $request): bool => str_ends_with($request->url(), '/api/v1/health')), 'No call goes as nobody once the token has ended.');
        $this->assertSame('oldRenewal', $this->app->make(SessionSignInStore::class)->grant()?->refreshToken);
    }

    public function test_a_return_with_another_state_is_refused_and_calls_nothing(): void
    {
        Http::fake();
        $this->get('/signIn');

        $this->get('/signIn/return?code=theCode&state=notTheState')
            ->assertStatus(400)
            ->assertSee('data-refusal="stateMismatch"', false)
            ->assertSee('Sign in again');
        Http::assertNothingSent();
        $this->assertNull(session(SessionSignInStore::GRANT));
    }

    public function test_a_return_with_no_sign_in_started_is_refused(): void
    {
        $this->get('/signIn/return?code=theCode&state=anything')->assertStatus(400)->assertSee('data-refusal="nothingPending"', false);
    }

    public function test_a_return_with_the_servers_error_signs_nobody_in(): void
    {
        $state = $this->queryOf((string) $this->get('/signIn')->headers->get('Location'))['state'];

        $this->get('/signIn/return?error=access_denied&state='.$state)->assertStatus(400)->assertSee('data-refusal="notSignedIn"', false);
    }

    public function test_a_code_the_token_address_refuses_signs_nobody_in(): void
    {
        Http::fake([self::TOKEN_ADDRESS => Http::response(['error' => 'invalid_grant', 'error_description' => 'The code was used.'], 400)]);
        $state = $this->queryOf((string) $this->get('/signIn')->headers->get('Location'))['state'];

        $this->get('/signIn/return?code=usedCode&state='.$state)->assertStatus(400)->assertSee('data-refusal="refused"', false);
        $this->get('/portal')->assertRedirect();
    }

    public function test_a_token_address_that_fails_is_answered_as_unavailable(): void
    {
        Http::fake([self::TOKEN_ADDRESS => Http::response('down', 500)]);
        $state = $this->queryOf((string) $this->get('/signIn')->headers->get('Location'))['state'];

        $this->get('/signIn/return?code=theCode&state='.$state)->assertStatus(503)->assertSee('data-refusal="unavailable"', false);
    }

    public function test_a_token_that_is_due_is_renewed_before_a_call_and_the_call_carries_the_new_one(): void
    {
        Http::fake([
            self::TOKEN_ADDRESS => Http::response(['token_type' => 'Bearer', 'expires_in' => 600, 'access_token' => 'newToken', 'refresh_token' => 'newRenewal']),
            'https://api.mh.test/api/v1/health' => Http::response(['status' => 'ok', 'checks' => []]),
        ]);
        $this->withSession([SessionSignInStore::GRANT => (new TokenGrant('oldToken', 'oldRenewal', time() + 5))->toArray()]);
        $this->app->make('session.store')->start();

        $this->assertInstanceOf(Health::class, $this->app->make(ApiClient::class)->readHealth());

        Http::assertSent(static fn (SentRequest $request): bool => $request->url() === self::TOKEN_ADDRESS
            && $request['grant_type'] === 'refresh_token' && $request['refresh_token'] === 'oldRenewal');
        Http::assertSent(static fn (SentRequest $request): bool => str_ends_with($request->url(), '/api/v1/health')
            && $request->header('Authorization') === ['Bearer newToken']
            && $request->header('MH-Integration-Key') === [(string) getenv('MH_FRONTEND_KEY')]);
        $this->assertSame('newRenewal', $this->app->make(SessionSignInStore::class)->grant()?->refreshToken);
    }

    public function test_on_the_connectors_listener_every_address_the_frontend_makes_is_https(): void
    {
        Http::fake([self::TOKEN_ADDRESS => Http::response(['token_type' => 'Bearer', 'expires_in' => 600, 'access_token' => 'personToken', 'refresh_token' => 'renewalValue']), 'https://api.mh.test/api/v1/*' => Http::response(['error' => ['code' => 'permissionMissing', 'message' => 'You may not do that.', 'devMessage' => 'Not held.', 'fields' => new \stdClass]], 403)]);
        $connector = ['MH_LISTENER' => 'connector', 'REMOTE_ADDR' => 'unix:', 'HTTP_X_FORWARDED_PROTO' => 'https'];

        $start = $this->call('GET', '/signIn', ['returnTo' => '/portal'], server: $connector);
        $query = $this->queryOf((string) $start->headers->get('Location'));
        $this->assertSame('https://localhost/signIn/return', $query['redirect_uri']);

        $this->call('GET', '/signIn/return', ['code' => 'theCode', 'state' => $query['state']], server: $connector)->assertRedirect('/portal');
        Http::assertSent(static fn (SentRequest $request): bool => $request['redirect_uri'] === 'https://localhost/signIn/return');

        $portal = (string) $this->call('GET', '/portal', server: $connector)->getContent();
        $this->assertStringContainsString('action="https://localhost/signOut"', $portal);
        $this->assertStringContainsString('href="https://localhost/portal"', $portal);
        $this->assertStringNotContainsString('http://localhost', $portal);
    }

    public function test_on_the_connectors_listener_a_page_the_front_reached_over_plain_http_is_sent_to_https_before_anything_runs(): void
    {
        Http::fake();

        $start = $this->call('GET', '/signIn', ['returnTo' => '/portal'], server: ['MH_LISTENER' => 'connector', 'REMOTE_ADDR' => 'unix:', 'HTTP_X_FORWARDED_PROTO' => 'http']);

        $this->assertSame(308, $start->getStatusCode());
        $this->assertSame('https://localhost/signIn?returnTo=%2Fportal', $start->headers->get('Location'));
        Http::assertNothingSent();
    }

    public function test_the_next_request_of_one_browser_reads_the_renewed_token_and_sends_the_renewal_value_once(): void
    {
        $this->fakeRenewalAndHealth();
        $id = $this->browserWithADueToken();

        $first = $this->asANewProcess()->withCookie('__Host-mhSession', $id)->get('/callsTheApi')->assertOk();
        $second = $this->asANewProcess()->withCookie('__Host-mhSession', $id)->get('/callsTheApi')->assertOk();

        $this->assertSame(['newToken', 'newToken'], [$first->getContent(), $second->getContent()]);
        $this->assertCount(1, Http::recorded(static fn (SentRequest $request): bool => $request->url() === self::TOKEN_ADDRESS));
    }

    public function test_a_request_waits_while_another_of_the_same_browser_holds_its_session(): void
    {
        $this->fakeRenewalAndHealth();
        $id = $this->browserWithADueToken();
        $locks = $this->app->make(CacheManager::class)->store('sessionLocks')->getStore();
        $this->assertInstanceOf(LockProvider::class, $locks, 'The store is one every PHP worker can lock in.');
        $held = $locks->lock('session:'.$id, 30);
        $this->assertTrue($held->get());
        config(['session.block_wait_seconds' => 0]);

        $this->asANewProcess()->withCookie('__Host-mhSession', $id)->get('/callsTheApi')->assertStatus(503)->assertSee('data-testid="busy"', false);
        Http::assertNothingSent();

        $held->release();
        $this->asANewProcess()->withCookie('__Host-mhSession', $id)->get('/callsTheApi')->assertOk()->assertSee('newToken');
    }

    public function test_signing_out_ends_the_sign_in_session_and_forgets_the_session(): void
    {
        Http::fake([
            'https://api.mh.test/api/v1/tokens/current' => Http::response([
                'personId' => 'Person0000000000000001', 'clientId' => 'Client0000000000000001', 'personalTokenId' => null,
                'scope' => 'everything', 'issuedAt' => gmdate('Y-m-d\\TH:i:s\\Z', time()), 'expiresAt' => gmdate('Y-m-d\\TH:i:s\\Z', time() + 600),
                'signInSessionId' => 'Session000000000000001', 'factors' => [], 'rolePowersLive' => false, 'rolePowersUntil' => null,
            ]),
            'https://api.mh.test/api/v1/people/*' => Http::response('', 204),
        ]);
        $this->withSession([SessionSignInStore::GRANT => (new TokenGrant('personToken', 'renewal', time() + 600))->toArray()]);

        $this->post('/signOut')->assertRedirect('http://localhost');

        Http::assertSent(static fn (SentRequest $request): bool => $request->method() === 'DELETE'
            && $request->url() === 'https://api.mh.test/api/v1/people/Person0000000000000001/signInSessions/Session000000000000001'
            && $request->header('Authorization') === ['Bearer personToken']);
        $this->assertNull(session(SessionSignInStore::GRANT));
        $this->get('/portal')->assertRedirect();
    }

    public function test_a_sign_out_the_api_cannot_answer_says_so_and_leads_to_the_sign_in_pages_own_sign_out(): void
    {
        Http::fake(['https://api.mh.test/*' => Http::response(['error' => ['code' => 'unavailable', 'message' => 'Not now.', 'devMessage' => 'Down.', 'fields' => new \stdClass]], 503)]);
        $this->withSession([SessionSignInStore::GRANT => (new TokenGrant('personToken', 'renewal', time() + 600))->toArray()]);

        $this->post('/signOut')->assertRedirect('http://localhost/signOut/notFinished');

        $this->assertNull(session(SessionSignInStore::GRANT));
        $page = $this->get('/signOut/notFinished');
        $page->assertOk()->assertSee('data-testid="signOutNotFinished"', false);
        $page->assertSee('href="https://signin.mh.test/signIn/signOut"', false);
        $page->assertSee('may still be signed in');
    }

    /**
     * Answer a renewal with a new token, once, and the health call; and give the frontend a page that
     * calls the API and shows the token it was sent with.
     */
    private function fakeRenewalAndHealth(): void
    {
        Http::fake([
            self::TOKEN_ADDRESS => Http::sequence()->push(['token_type' => 'Bearer', 'expires_in' => 600, 'access_token' => 'newToken', 'refresh_token' => 'newRenewal']),
            'https://api.mh.test/api/v1/health' => Http::response(['status' => 'ok', 'checks' => []]),
        ]);
        Route::middleware('web')->get('/callsTheApi', function (): string {
            $this->app->make(ApiClient::class)->readHealth();
            $sent = Http::recorded(static fn (SentRequest $request): bool => str_ends_with($request->url(), '/api/v1/health'))->last();

            return is_array($sent) ? substr((string) ($sent[0]->header('Authorization')[0] ?? ''), strlen('Bearer ')) : '';
        });
    }

    /**
     * A browser signed in with a token due for renewal, its session written to the session store.
     *
     * @return string The session id its cookie names.
     */
    private function browserWithADueToken(): string
    {
        $this->withSession([SessionSignInStore::GRANT => (new TokenGrant('oldToken', 'oldRenewal', time() + 5))->toArray()]);

        return $this->sessionId($this->get('/')->assertOk());
    }

    /**
     * Forget the session the test has held in memory, so the next request reads the browser's session
     * from the store as another PHP worker would.
     */
    private function asANewProcess(): static
    {
        $this->app->make(SessionManager::class)->forgetDrivers();
        $this->app->forgetInstance('session.store');

        return $this;
    }

    /**
     * The query of an address.
     *
     * @param  string  $address  The address.
     * @return array<string, string>
     */
    private function queryOf(string $address): array
    {
        parse_str((string) parse_url($address, PHP_URL_QUERY), $query);

        /** @var array<string, string> $query */
        return $query;
    }

    /**
     * The session id an answer's cookie names.
     *
     * @param  TestResponse<Response>  $response  The answer.
     */
    private function sessionId(TestResponse $response): string
    {
        $cookie = $response->getCookie('__Host-mhSession');
        $this->assertNotNull($cookie);

        return (string) $cookie->getValue();
    }
}
