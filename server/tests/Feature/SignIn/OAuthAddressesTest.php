<?php

declare(strict_types=1);

namespace Tests\Feature\SignIn;

use App\Console\Commands\Test\FrontendCredentials;
use App\Contracts\ActorContext;
use App\Contracts\People\SuspensionRepository;
use App\Contracts\RateLimits\FailureLimit;
use App\Contracts\SignIn\SignInSessionRepository;
use App\Enums\ActorType;
use App\Enums\AddressVoucher;
use App\Enums\Catalogue\CountedBy;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\CredentialType;
use App\Enums\SignIn\SignInFactor;
use App\Enums\SignIn\SignInSessionEnd;
use App\Http\Middleware\SignIn\ActAtTokenAddress;
use App\Http\Middleware\SignIn\IssueInOneTransaction;
use App\Models\SignIn\Client;
use App\Models\SignIn\SignInSession;
use App\Services\RateLimits\BlockedAddresses;
use App\Services\RateLimits\SourceLimiter;
use App\Services\RateLimits\TrustedCallerAddress;
use App\Services\SignIn\ClientService;
use App\Services\SignIn\TokenAddressLimiter;
use App\Support\ActedBy;
use App\Support\Api\KeyOnlyCallerIdentifier;
use App\Support\Api\RefusalResponse;
use App\Support\RateLimits\IpAddress;
use App\Support\RateLimits\IpRange;
use App\Support\RateLimits\RateLimitSettings;
use Database\Fixtures\CallerFixture;
use Database\Fixtures\FrontendFixture;
use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Hashing\Hasher;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Bridge\AccessTokenRepository;
use League\OAuth2\Server\AuthorizationServer;
use League\OAuth2\Server\Entities\AccessTokenEntityInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Tests\ApiTestCase;
use Tests\Support\FakeActorContext;
use Tests\Support\MemoryLogger;
use Tests\Support\RateLimits\LimiterStore;
use Tests\Support\SignInPages\CountingHasher;

/**
 * Passport's two addresses, as this system narrows them (docs/design.md API-14, API-15, API-24, R53,
 * D167): the authorization code flow with PKCE, end to end, from a browser signed in at the sign-in
 * pages to a token the API accepts; the hand-off to the sign-in page for a browser that is not; a
 * request without an S256 challenge, with a wrong verifier or to an address not registered, refused; a
 * code or a renewal value presented a second time ending the sign-in session and every token of it;
 * renewal rotating; and a removed client able to do nothing.
 */
final class OAuthAddressesTest extends SignInTestCase
{
    public function test_the_code_flow_gives_a_token_the_api_accepts_for_the_signed_in_session(): void
    {
        $person = $this->people->withSignIn();
        $session = $this->app->make(SignInSessionRepository::class)->start($person, SignInFactor::Password, CallerFixture::DEVICE, CallerFixture::ADDRESS);
        $client = $this->callers->client();
        [$verifier, $challenge] = $this->pkce();

        $state = 'state-'.Str::random(16);
        $authorized = $this->signedInBrowser($session)->get($this->authorizeAddress($client, $challenge, $state));
        $code = $this->codeFrom($authorized, $client['returnAddress'], $state);
        $before = time();
        $exchanged = $this->tokenAddress($this->codeForm($client, $code, $verifier));
        $passed = time() - $before;

        $exchanged->assertStatus(200)->assertJsonPath('token_type', 'Bearer');
        $this->assertSame('no-store', $exchanged->headers->get('Cache-Control'));
        $this->assertIsString($exchanged->json('refresh_token'));
        // The OAuth library reads the system clock twice, once to set the token's end and once to count the
        // seconds left to it, so a second that ticks during the exchange is one fewer: the setting's
        // seconds, less only the seconds that passed while the token was given.
        $this->assertContains($exchanged->json('expires_in'), range($this->settings->integer('signInTokenSeconds') - $passed, $this->settings->integer('signInTokenSeconds')));
        $current = $this->callOperation('GET', '/api/v1/tokens/current', headers: ['Authorization' => 'Bearer '.$exchanged->json('access_token')]);
        $current->assertStatus(200)
            ->assertJsonPath('person.id', $person->public_id)
            ->assertJsonPath('signInSessionId', $session->public_id)
            ->assertJsonPath('clientId', $client['client']->public_id)
            ->assertJsonPath('scopes', ['everything'])
            ->assertJsonPath('factors.0.factor', 'password');
        $claims = json_decode((string) base64_decode(strtr(explode('.', (string) $exchanged->json('access_token'))[1], '-_', '+/'), true), true);
        $this->assertIsArray($claims);
        $this->assertSame($session->public_id, $claims['sub'], 'A token names its sign-in session, never the person (R54).');
    }

    public function test_a_browser_that_is_not_signed_in_is_sent_to_the_sign_in_page_and_back(): void
    {
        $client = $this->callers->client();
        [, $challenge] = $this->pkce();
        $address = $this->authorizeAddress($client, $challenge, 'state-'.Str::random(16));

        $response = $this->get($address);

        $response->assertStatus(302);
        $this->assertSame('/signIn', parse_url((string) $response->headers->get('Location'), PHP_URL_PATH));
        $intended = (string) session('url.intended');
        $this->assertSame('/oauth/authorize', parse_url($intended, PHP_URL_PATH), 'The sign-in page sends the browser back to the authorization address.');
        parse_str((string) parse_url($intended, PHP_URL_QUERY), $kept);
        parse_str((string) parse_url($address, PHP_URL_QUERY), $sent);
        ksort($kept);
        ksort($sent);
        $this->assertSame($sent, $kept, 'It comes back with the request it was sent with.');
    }

    public function test_a_request_without_an_s256_challenge_or_for_another_scope_is_refused(): void
    {
        $client = $this->callers->client();
        $session = $this->callers->signedIn(client: $client)['session'];
        [, $challenge] = $this->pkce();
        $state = 'state-'.Str::random(16);
        $browser = $this->signedInBrowser($session);
        $codesBefore = DB::table('oauth_auth_codes')->where('user_id', $session->public_id)->count();

        $none = $browser->get($this->authorizeAddress($client, $challenge, $state, ['code_challenge' => null, 'code_challenge_method' => null]));
        $plain = $browser->get($this->authorizeAddress($client, $challenge, $state, ['code_challenge_method' => 'plain']));
        $scope = $browser->get($this->authorizeAddress($client, $challenge, $state, ['scope' => 'payLink']));

        $none->assertStatus(400)->assertJsonPath('error', 'invalid_request');
        $plain->assertStatus(400)->assertJsonPath('error', 'invalid_request');
        $scope->assertStatus(400)->assertJsonPath('error', 'invalid_scope');
        $this->assertSame($codesBefore, DB::table('oauth_auth_codes')->where('user_id', $session->public_id)->count(), 'No code is issued.');
    }

    public function test_an_address_the_client_did_not_register_exactly_is_refused(): void
    {
        $client = $this->callers->client();
        $session = $this->callers->signedIn(client: $client)['session'];
        [, $challenge] = $this->pkce();

        $response = $this->signedInBrowser($session)->get($this->authorizeAddress($client, $challenge, 'state-'.Str::random(16), ['redirect_uri' => $client['returnAddress'].'/elsewhere']));

        $response->assertStatus(401)->assertJsonPath('error', 'invalid_client');
    }

    public function test_a_caller_over_the_limit_at_the_token_address_is_answered_in_oauth_terms_with_the_time_to_wait(): void
    {
        $this->settings->set(RateLimitSettings::perSource(RateLimitClass::SignIn), 2);
        $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:4:'.bin2hex(random_bytes(2)).'::1']);
        $form = ['grant_type' => 'refresh_token', 'refresh_token' => Str::random(40), 'client_id' => Str::random(22), 'client_secret' => Str::random(40)];

        $this->tokenAddress($form)->assertStatus(401)->assertJsonPath('error', 'invalid_client');
        $this->tokenAddress($form)->assertStatus(401);
        $limited = $this->tokenAddress($form);

        $limited->assertStatus(429)->assertJsonPath('error', 'slow_down');
        $this->assertIsString($limited->json('error_description'));
        $this->assertSame(['error', 'error_description'], array_keys((array) $limited->json()));
        $this->assertGreaterThan(0, (int) $limited->headers->get('Retry-After'));
        $this->assertStringContainsString('no-store', (string) $limited->headers->get('Cache-Control'));
    }

    public function test_a_blocked_address_at_either_oauth_address_is_answered_in_oauth_terms(): void
    {
        $address = '2001:db8:6:'.bin2hex(random_bytes(2)).'::1';
        $range = IpRange::parse($address) ?? throw new \LogicException('The test address is not an address.');
        $admin = $this->callers->admin();
        $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), fn (): mixed => DB::transaction(
            fn (): mixed => $this->app->make(BlockedAddresses::class)->block($range, 'For the test.', null, ActedBy::person($admin['person'])),
        ));
        $this->withServerVariables(['REMOTE_ADDR' => $address]);

        $token = $this->tokenAddress(['grant_type' => 'refresh_token', 'refresh_token' => Str::random(40), 'client_id' => Str::random(22), 'client_secret' => Str::random(40)]);
        $authorize = $this->get('/oauth/authorize?response_type=code&client_id='.Str::random(22));

        foreach ([$token, $authorize] as $refused) {
            $refused->assertStatus(403)->assertJsonPath('error', 'invalid_request');
            $this->assertSame(['error', 'error_description'], array_keys((array) $refused->json()));
        }
        $this->get('/api/v1/health')->assertStatus(403)->assertJsonPath('error.code', 'addressBlocked');
    }

    public function test_a_wrong_verifier_is_refused_and_gives_no_token(): void
    {
        $client = $this->callers->client();
        $session = $this->callers->signedIn(client: $client)['session'];
        [$verifier, $challenge] = $this->pkce();
        $code = $this->codeFor($client, $session, $challenge);
        $tokensBefore = DB::table('oauth_access_tokens')->where('user_id', $session->public_id)->count();

        $response = $this->tokenAddress($this->codeForm($client, $code, Str::random(64)));

        $response->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
        $this->assertNull($response->json('access_token'));
        $this->assertSame($tokensBefore, DB::table('oauth_access_tokens')->where('user_id', $session->public_id)->count());
        $this->tokenAddress($this->codeForm($client, $code, $verifier))->assertStatus(200);
        $this->assertNull($this->stored($session)->ended_at, 'A refused exchange spends nothing, so the code given again is no copy (R60).');
    }

    public function test_a_code_whose_tokens_could_not_be_issued_can_be_presented_again_and_ends_nothing(): void
    {
        $client = $this->callers->client();
        $session = $this->callers->signedIn(client: $client)['session'];
        [$verifier, $challenge] = $this->pkce();
        $code = $this->codeFor($client, $session, $challenge);
        $failing = new class($this->app->make(Dispatcher::class)) extends AccessTokenRepository
        {
            /** Whether the next token's insert fails. */
            public bool $fails = true;

            /**
             * Fail once, as a database gone for a moment would, then store as the library does.
             *
             * @param  AccessTokenEntityInterface  $accessTokenEntity  The token.
             */
            #[\Override]
            public function persistNewAccessToken(AccessTokenEntityInterface $accessTokenEntity): void
            {
                if ($this->fails) {
                    $this->fails = false;

                    throw new \RuntimeException('The token could not be stored.');
                }
                parent::persistNewAccessToken($accessTokenEntity);
            }
        };
        $this->swap(AccessTokenRepository::class, $failing);
        $this->app->forgetInstance(AuthorizationServer::class);

        $failed = $this->tokenAddress($this->codeForm($client, $code, $verifier));
        $retried = $this->tokenAddress($this->codeForm($client, $code, $verifier));

        $failed->assertStatus(500)->assertJsonPath('error', 'server_error');
        $retried->assertStatus(200);
        $this->assertNull($this->stored($session)->ended_at);
        $this->callOperation('GET', '/api/v1/tokens/current', headers: ['Authorization' => 'Bearer '.$retried->json('access_token')])->assertStatus(200);
    }

    public function test_a_code_used_twice_is_refused_and_ends_the_session_and_its_tokens(): void
    {
        $client = $this->callers->client();
        $session = $this->callers->signedIn(client: $client, secondFactor: false)['session'];
        [$verifier, $challenge] = $this->pkce();
        $code = $this->codeFor($client, $session, $challenge);
        $first = $this->tokenAddress($this->codeForm($client, $code, $verifier));
        $first->assertStatus(200);
        $this->app->make(ActorContext::class)->forget();

        $second = $this->tokenAddress($this->codeForm($client, $code, $verifier));

        $second->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
        $stored = $this->stored($session);
        $this->assertNotNull($stored->ended_at);
        $this->assertSame(SignInSessionEnd::CodeReused, $stored->end_reason);
        $this->assertSame(1, $this->entries('signInSession', $session->public_id, 'updated'), 'The end is recorded through the audit path.');
        $this->assertEndedAtTheTokenAddress($session);
        $this->callOperation('GET', '/api/v1/tokens/current', headers: ['Authorization' => 'Bearer '.$first->json('access_token')])
            ->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
        $this->tokenAddress($this->renewForm($client, (string) $first->json('refresh_token')))->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
    }

    public function test_a_renewal_rotates_and_an_old_renewal_value_used_again_ends_the_session(): void
    {
        $signedIn = $this->callers->signedIn();
        $client = ['client' => $signedIn['client'], 'secret' => $signedIn['secret'], 'returnAddress' => $signedIn['client']->redirect_uris[0]];

        $renewed = $this->tokenAddress($this->renewForm($client, $signedIn['refreshToken']));

        $renewed->assertStatus(200);
        $this->assertNotSame($signedIn['refreshToken'], $renewed->json('refresh_token'));
        $this->callOperation('GET', '/api/v1/tokens/current', headers: ['Authorization' => 'Bearer '.$renewed->json('access_token')])->assertStatus(200);
        $this->callOperation('GET', '/api/v1/tokens/current', headers: $signedIn['headers'])->assertStatus(401);
        $this->app->make(ActorContext::class)->forget();

        $again = $this->tokenAddress($this->renewForm($client, $signedIn['refreshToken']));

        $again->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
        $this->assertSame(SignInSessionEnd::RenewalReused, $this->stored($signedIn['session'])->end_reason);
        $this->assertEndedAtTheTokenAddress($signedIn['session']);
        $this->callOperation('GET', '/api/v1/tokens/current', headers: ['Authorization' => 'Bearer '.$renewed->json('access_token')])->assertStatus(401);
        $this->tokenAddress($this->renewForm($client, (string) $renewed->json('refresh_token')))->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
    }

    public function test_a_session_ended_by_a_renewal_value_used_twice_through_a_frontend_is_recorded_from_the_browsers_address(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:d:'.bin2hex(random_bytes(2)).'::1']);
        [$client, $key] = $this->frontend();
        $browser = '2001:db8:e:'.bin2hex(random_bytes(2)).'::1';
        $signedIn = $this->callers->signedIn(client: $client);
        $this->tokenAddress($this->renewForm($client, $signedIn['refreshToken']), $this->stated($key, $browser))->assertStatus(200);
        $this->app->make(ActorContext::class)->forget();

        $this->tokenAddress($this->renewForm($client, $signedIn['refreshToken']), $this->stated($key, $browser))->assertStatus(400);

        $entry = DB::table('audit_entries')->where('record_type', 'signInSession')->where('record_public_id', $signedIn['session']->public_id)->where('action', 'updated')->orderByDesc('sequence')->first();
        $this->assertNotNull($entry);
        $this->assertSame(ActAtTokenAddress::CAUSE, $entry->cause);
        $this->assertSame(IpAddress::parse($browser)?->text(), $entry->stated_address, 'The trail keeps the browser\'s address in its canonical text.');
        $this->assertSame(AddressVoucher::FrontendKey->value, $entry->address_vouched_by);
        $this->assertIsString($entry->vouching_integration_key_id);
        $this->assertNotSame('', $entry->vouching_integration_key_id);
    }

    public function test_a_suspended_persons_code_and_renewal_value_are_refused(): void
    {
        $signedIn = $this->callers->signedIn();
        $client = ['client' => $signedIn['client'], 'secret' => $signedIn['secret'], 'returnAddress' => $signedIn['client']->redirect_uris[0]];
        [$verifier, $challenge] = $this->pkce();
        $code = $this->codeFor($client, $signedIn['session'], $challenge);

        $this->app->make(SuspensionRepository::class)->suspend($signedIn['person'], 'For the test.', ActedBy::person($this->people->person()));

        $this->tokenAddress($this->codeForm($client, $code, $verifier))->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
        $this->tokenAddress($this->renewForm($client, $signedIn['refreshToken']))->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
    }

    public function test_a_session_idle_past_its_limit_can_exchange_no_code_and_renew_nothing(): void
    {
        $this->settings->set('signInIdleSeconds', 600);
        $signedIn = $this->callers->signedIn();
        $client = ['client' => $signedIn['client'], 'secret' => $signedIn['secret'], 'returnAddress' => $signedIn['client']->redirect_uris[0]];
        $this->travel(500)->seconds();
        [$verifier, $challenge] = $this->pkce();
        $code = $this->codeFor($client, $signedIn['session'], $challenge);

        $this->travel(200)->seconds();

        $this->tokenAddress($this->codeForm($client, $code, $verifier))->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
        $this->tokenAddress($this->renewForm($client, $signedIn['refreshToken']))->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
    }

    public function test_junk_from_an_address_past_its_count_is_refused_while_a_genuine_renewal_from_it_and_another_addresss_exchange_go_through(): void
    {
        $this->settings->set(RateLimitSettings::perSource(RateLimitClass::SignIn), 2);
        $this->settings->set(RateLimitSettings::perTarget(RateLimitClass::SignIn), 10);
        $client = $this->callers->client();
        $spender = $this->callers->signedIn(client: $client);
        $other = $this->callers->signedIn(client: $client);
        $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:7:'.bin2hex(random_bytes(2)).'::a']);

        $this->tokenAddress($this->renewForm($client, Str::random(40)))->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
        $this->tokenAddress($this->renewForm($client, Str::random(40)))->assertStatus(400);
        $junk = $this->tokenAddress($this->renewForm($client, Str::random(40)));
        $renewedThere = $this->tokenAddress($this->renewForm($client, $spender['refreshToken']));
        $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:7:'.bin2hex(random_bytes(2)).'::b']);
        $code = $this->callers->authorize($other['session'], $client);
        $exchanged = $this->tokenAddress($this->codeForm($client, $code['code'], $code['verifier']));
        $renewed = $this->tokenAddress($this->renewForm($client, (string) $exchanged->json('refresh_token')));

        $junk->assertStatus(429)->assertJsonPath('error', 'slow_down');
        $renewedThere->assertStatus(200)->assertJsonPath('token_type', 'Bearer');
        $exchanged->assertStatus(200);
        $renewed->assertStatus(200)->assertJsonPath('token_type', 'Bearer');
        $this->assertNull($this->stored($spender['session'])->ended_at);
    }

    public function test_through_a_frontends_key_an_ended_sign_in_is_still_told_invalid_grant_past_the_addresss_count(): void
    {
        $this->settings->set(RateLimitSettings::perSource(RateLimitClass::SignIn), 2);
        $this->settings->set(RateLimitSettings::perTarget(RateLimitClass::SignIn), 10);
        $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:7:'.bin2hex(random_bytes(2)).'::c']);
        [$client, $key] = $this->frontend();
        $browserAddress = '2001:db8:7:'.bin2hex(random_bytes(2)).'::d';
        $browser = $this->stated($key, $browserAddress);
        $signedIn = $this->callers->signedIn(client: $client);
        $renewed = $this->tokenAddress($this->renewForm($client, $signedIn['refreshToken']), $browser);
        $renewed->assertStatus(200);
        $this->app->make(ActorContext::class)->forget();
        $this->tokenAddress($this->renewForm($client, $signedIn['refreshToken']), $browser)->assertStatus(400);
        $this->assertNotNull($this->stored($signedIn['session'])->ended_at, 'The old value came back, so the sign-in has ended.');
        foreach (range(1, 3) as $junk) {
            $this->tokenAddress($this->renewForm($client, Str::random(40)), $browser)->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
        }

        $ended = $this->tokenAddress($this->renewForm($client, (string) $renewed->json('refresh_token')), $browser);
        $this->withServerVariables(['REMOTE_ADDR' => $browserAddress]);
        $straight = $this->tokenAddress($this->renewForm($client, Str::random(40)));

        $ended->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
        $straight->assertStatus(429)->assertJsonPath('error', 'slow_down');
    }

    public function test_past_the_failure_number_a_right_client_secret_with_a_grant_that_is_not_one_reads_as_a_wrong_one(): void
    {
        $this->settings->set(RateLimitSettings::failuresPerMinute(RateLimitClass::SignIn), 1);
        $this->settings->set(RateLimitSettings::perSource(RateLimitClass::SignIn), 30);
        $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:8:'.bin2hex(random_bytes(2)).'::1']);
        $client = $this->callers->client();
        $wrong = ['client' => $client['client'], 'secret' => Str::random(43), 'returnAddress' => $client['returnAddress']];

        $this->tokenAddress($this->renewForm($wrong, Str::random(40)))->assertStatus(401)->assertJsonPath('error', 'invalid_client');
        $wrongAgain = $this->tokenAddress($this->renewForm($wrong, Str::random(40)));
        $rightWithJunk = $this->tokenAddress($this->renewForm($client, Str::random(40)));

        $wrongAgain->assertStatus(429)->assertJsonPath('error', 'slow_down');
        $rightWithJunk->assertStatus(429)->assertJsonPath('error', 'slow_down');
    }

    public function test_the_token_addresss_transaction_ends_each_statement_and_each_wait_for_a_lock_well_before_the_frontend_stops_waiting(): void
    {
        $client = $this->callers->client();
        $signedIn = $this->callers->signedIn(client: $client);
        $bounds = [];
        DB::listen(static function (QueryExecuted $query) use (&$bounds): void {
            if (str_contains($query->sql, 'set_config') && in_array($query->bindings[0] ?? null, ['statement_timeout', 'lock_timeout'], true)) {
                $bounds[(string) $query->bindings[0]] = [(string) ($query->bindings[1] ?? ''), $query->connection->transactionLevel()];
            }
        });

        $this->tokenAddress($this->renewForm($client, $signedIn['refreshToken']))->assertStatus(200);

        $this->assertSame(['statement_timeout' => ['10000ms', 1], 'lock_timeout' => ['10000ms', 1]], ApiTestCase::withoutTags($bounds), 'Set inside the call\'s one transaction, and so local to it.');
        $this->assertLessThan(35, IssueInOneTransaction::DATABASE_WAIT_SECONDS * 3, 'A handful of statements stuck at the bound still end before the frontend\'s wait of 35 seconds.');
        $this->assertSame('0', (string) DB::selectOne("SELECT current_setting('lock_timeout') AS setting")?->setting, 'Nothing of it outlasts the call.');
    }

    public function test_calls_answered_with_tokens_are_counted_against_no_address(): void
    {
        $this->settings->set(RateLimitSettings::perSource(RateLimitClass::SignIn), 1);
        $this->settings->set(RateLimitSettings::perTarget(RateLimitClass::SignIn), 10);
        $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:f:'.bin2hex(random_bytes(2)).'::1']);
        $client = $this->callers->client();
        $signedIn = $this->callers->signedIn(client: $client);
        $refreshToken = $signedIn['refreshToken'];
        foreach (range(1, 3) as $renewal) {
            $renewed = $this->tokenAddress($this->renewForm($client, $refreshToken));
            $renewed->assertStatus(200);
            $refreshToken = (string) $renewed->json('refresh_token');
        }

        $first = $this->tokenAddress($this->renewForm($client, Str::random(40)));
        $second = $this->tokenAddress($this->renewForm($client, Str::random(40)));

        $first->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
        $second->assertStatus(429)->assertJsonPath('error', 'slow_down');
    }

    public function test_an_address_stated_with_no_key_is_ignored_and_the_call_is_counted_by_its_connection(): void
    {
        $this->settings->set(RateLimitSettings::perSource(RateLimitClass::SignIn), 1);
        $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:8:'.bin2hex(random_bytes(2)).'::1']);
        $client = $this->callers->client();

        $this->tokenAddress($this->renewForm($client, Str::random(40)), ['MH-Caller-Address' => '2001:db8:9::1'])->assertStatus(400);
        $limited = $this->tokenAddress($this->renewForm($client, Str::random(40)), ['MH-Caller-Address' => '2001:db8:9::2']);

        $limited->assertStatus(429)->assertJsonPath('error', 'slow_down');
    }

    public function test_a_key_that_is_not_live_is_answered_invalid_client_and_counted_as_a_refused_credential(): void
    {
        // The two calls must fall in one minute of the clock, since failures are counted by the minute.
        $this->freezeTime();
        $this->settings->set(RateLimitSettings::failuresPerMinute(RateLimitClass::SignIn), 1);
        $address = '2001:db8:a:'.bin2hex(random_bytes(2)).'::1';
        $this->withServerVariables(['REMOTE_ADDR' => $address]);
        [$client] = $this->frontend();
        $form = $this->renewForm($client, Str::random(40));
        $notLive = $this->stated('mhk_notAKeyAtAll_'.Str::random(32), '2001:db8:b::1');

        $refused = $this->tokenAddress($form, $notLive);
        $limited = $this->tokenAddress($form, $notLive);
        $unkeyed = $this->tokenAddress($form);

        $refused->assertStatus(401)->assertJsonPath('error', 'invalid_client');
        $this->assertSame(['error', 'error_description'], array_keys((array) $refused->json()));
        $limited->assertStatus(429)->assertJsonPath('error', 'slow_down');
        $unkeyed->assertStatus(429)->assertJsonPath('error', 'slow_down');
        $this->assertSame(2, (int) DB::table('security_events')->where('type', 'badCredential')->where('subject', IpAddress::parse($address)?->countedAs())->sum('count'));
    }

    public function test_a_wrong_client_secret_is_a_refused_credential_and_past_the_failure_number_is_refused_while_the_right_one_still_renews(): void
    {
        $this->settings->set(RateLimitSettings::failuresPerMinute(RateLimitClass::SignIn), 2);
        $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:c:'.bin2hex(random_bytes(2)).'::1']);
        $client = $this->callers->client();
        $signedIn = $this->callers->signedIn(client: $client);
        $wrong = ['client' => $client['client'], 'secret' => Str::random(43), 'returnAddress' => $client['returnAddress']];

        $this->tokenAddress($this->renewForm($wrong, $signedIn['refreshToken']))->assertStatus(401)->assertJsonPath('error', 'invalid_client');
        $this->tokenAddress($this->renewForm($wrong, $signedIn['refreshToken']))->assertStatus(401);
        $limited = $this->tokenAddress($this->renewForm($wrong, $signedIn['refreshToken']));
        $renewed = $this->tokenAddress($this->renewForm($client, $signedIn['refreshToken']));

        $limited->assertStatus(429)->assertJsonPath('error', 'slow_down');
        $renewed->assertStatus(200)->assertJsonPath('token_type', 'Bearer');
    }

    public function test_a_renewal_is_answered_with_its_tokens_whatever_the_limiters_store_does_after_they_are_committed(): void
    {
        $client = $this->callers->client();
        $signedIn = $this->callers->signedIn(client: $client);
        $limiter = new class($this->app->make('cache')->store('array')) extends RateLimiter
        {
            /**
             * Count as Laravel's limiter does inside a transaction, and throw on every count written once
             * the call's transaction has ended.
             *
             * @param  string  $key  The count's key.
             * @param  int  $decaySeconds  The window, in seconds.
             * @param  int  $amount  How much to add.
             */
            #[\Override]
            public function increment(mixed $key, mixed $decaySeconds = 60, mixed $amount = 1): int
            {
                if (DB::transactionLevel() === 0) {
                    throw new \RuntimeException('The limiter\'s store is gone.');
                }

                return parent::increment($key, $decaySeconds, $amount);
            }
        };
        $log = new MemoryLogger;
        $this->swap(LoggerInterface::class, $log);
        $this->swap(RateLimiter::class, $limiter);
        foreach ([SourceLimiter::class, FailureLimit::class, TokenAddressLimiter::class, AuthorizationServer::class] as $made) {
            $this->app->forgetInstance($made);
        }

        $renewed = $this->tokenAddress($this->renewForm($client, $signedIn['refreshToken']));

        $renewed->assertStatus(200)->assertJsonPath('token_type', 'Bearer');
        $this->assertIsString($renewed->json('refresh_token'));
        $this->assertTrue($log->has('error', 'A count of the token address could not be written after its tokens were committed; the tokens are given'));
    }

    public function test_an_address_over_the_sign_in_pages_count_and_its_failures_still_exchanges_and_renews(): void
    {
        $this->settings->set(RateLimitSettings::perSource(RateLimitClass::SignIn), 2);
        $this->settings->set(RateLimitSettings::perTarget(RateLimitClass::SignIn), 10);
        $this->settings->set(RateLimitSettings::failuresPerMinute(RateLimitClass::SignIn), 1);
        $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:5:'.bin2hex(random_bytes(2)).'::1']);
        [$client, $key] = $this->frontend();
        $browser = '2001:db8:6:'.bin2hex(random_bytes(2)).'::1';
        $limiter = $this->app->make(SourceLimiter::class);
        // The pages count an IPv6 caller by its /64, as the token address does.
        $pages = [[CountedBy::Address, SourceLimiter::countedAs($browser), 2]];
        foreach (range(1, 3) as $spent) {
            $limiter->limitCounts(RateLimitClass::SignIn, $pages);
            $limiter->countRefusedCredential(RateLimitClass::SignIn, $browser);
        }
        $this->assertInstanceOf(RefusalResponse::class, $limiter->limitCounts(RateLimitClass::SignIn, $pages), 'The pages count is spent.');
        $this->assertSame(1, $this->failures($browser), 'The address is at the sign-in class\'s number of failures.');
        $signedIn = $this->callers->signedIn(client: $client);
        $code = $this->callers->authorize($signedIn['session'], $client);

        $exchanged = $this->tokenAddress($this->codeForm($client, $code['code'], $code['verifier']), $this->stated($key, $browser));
        $refreshToken = (string) $exchanged->json('refresh_token');
        foreach (range(1, 3) as $renewal) {
            $renewed = $this->tokenAddress($this->renewForm($client, $refreshToken), $this->stated($key, $browser));
            $renewed->assertStatus(200);
            $refreshToken = (string) $renewed->json('refresh_token');
        }
        $junk = $this->tokenAddress($this->renewForm($client, Str::random(40)), $this->stated($key, $browser));

        $exchanged->assertStatus(200)->assertJsonPath('token_type', 'Bearer');
        $junk->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
    }

    public function test_a_refused_key_invalid_client_invalid_grant_and_a_malformed_call_are_each_one_failure_and_only_the_first_two_a_refused_credential(): void
    {
        $this->settings->set(RateLimitSettings::perSource(RateLimitClass::SignIn), 100);
        $this->stopTheClock();
        [$client] = $this->frontend();
        $wrong = ['client' => $client['client'], 'secret' => Str::random(43), 'returnAddress' => $client['returnAddress']];
        $calls = [
            'a refused key' => [$this->renewForm($client, Str::random(40)), $this->stated('mhk_notAKeyAtAll_'.Str::random(32), '2001:db8:b::1'), 401, 'invalid_client', 1],
            'invalid_client' => [$this->renewForm($wrong, Str::random(40)), [], 401, 'invalid_client', 1],
            'invalid_grant' => [$this->renewForm($client, Str::random(40)), [], 400, 'invalid_grant', 0],
            'a malformed call' => [['grant_type' => 'refresh_token', 'client_id' => $client['client']->public_id], [], 400, 'invalid_request', 0],
        ];
        foreach ($calls as $what => [$form, $headers, $status, $error, $refusedCredentials]) {
            $address = '2001:db8:1a:'.bin2hex(random_bytes(2)).'::1';
            $this->withServerVariables(['REMOTE_ADDR' => $address]);

            $this->tokenAddress($form, $headers)->assertStatus($status)->assertJsonPath('error', $error);

            $this->assertSame(1, $this->failures($address), "{$what} is one failure.");
            $this->assertSame($refusedCredentials, (int) DB::table('security_events')->where('type', 'badCredential')->where('subject', SourceLimiter::countedAs($address))->sum('count'), "{$what} and a refused credential.");
        }
    }

    public function test_the_failure_that_reaches_the_number_gets_its_own_answer_and_past_it_every_answer_without_tokens_is_replaced_while_tokens_are_given_and_never_counted(): void
    {
        $this->settings->set(RateLimitSettings::perSource(RateLimitClass::SignIn), 100);
        $this->settings->set(RateLimitSettings::perTarget(RateLimitClass::SignIn), 100);
        $this->settings->set(RateLimitSettings::failuresPerMinute(RateLimitClass::SignIn), 3);
        $this->stopTheClock();
        $client = $this->callers->client();
        $signedIn = $this->callers->signedIn(client: $client);
        $this->withServerVariables(['REMOTE_ADDR' => $address = '2001:db8:1b:'.bin2hex(random_bytes(2)).'::1']);
        $this->tokenAddress($this->renewForm($client, Str::random(40)))->assertStatus(400);
        $this->tokenAddress($this->renewForm($client, Str::random(40)))->assertStatus(400);

        $reaching = $this->tokenAddress($this->renewForm($client, Str::random(40)));
        $junk = $this->tokenAddress($this->renewForm($client, Str::random(40)));
        $malformed = $this->tokenAddress(['grant_type' => 'refresh_token', 'client_id' => $client['client']->public_id]);
        $renewed = $this->tokenAddress($this->renewForm($client, $signedIn['refreshToken']));
        $again = $this->tokenAddress($this->renewForm($client, (string) $renewed->json('refresh_token')));

        $reaching->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
        $junk->assertStatus(429)->assertJsonPath('error', 'slow_down');
        $this->assertGreaterThan(0, (int) $junk->headers->get('Retry-After'));
        $malformed->assertStatus(429)->assertJsonPath('error', 'slow_down');
        $renewed->assertStatus(200)->assertJsonPath('token_type', 'Bearer');
        $again->assertStatus(200);
        $this->assertSame(3, $this->failures($address), 'Nothing past the number, and no answer with tokens, is counted.');
        $this->assertSame(1, (int) DB::table('security_events')->where('type', 'failureLimitReached')->where('subject', SourceLimiter::countedAs($address))->sum('count'));
    }

    public function test_a_strangers_failures_at_a_shared_address_never_stop_a_vouched_browsers_renewal_and_its_invalid_grant_is_given_as_it_is(): void
    {
        $this->settings->set(RateLimitSettings::perSource(RateLimitClass::SignIn), 100);
        $this->settings->set(RateLimitSettings::perTarget(RateLimitClass::SignIn), 100);
        $this->settings->set(RateLimitSettings::failuresPerMinute(RateLimitClass::SignIn), 2);
        $this->stopTheClock();
        [$client, $key] = $this->frontend();
        $signedIn = $this->callers->signedIn(client: $client);
        $shared = '2001:db8:1c:'.bin2hex(random_bytes(2)).'::1';
        $this->withServerVariables(['REMOTE_ADDR' => $shared]);
        foreach (range(1, 3) as $guess) {
            $this->tokenAddress($this->renewForm($client, Str::random(40)));
        }
        $this->assertSame(2, $this->failures($shared), 'The stranger has spent the shared address\'s failures.');
        $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:1d:'.bin2hex(random_bytes(2)).'::1']);

        $junk = $this->tokenAddress($this->renewForm($client, Str::random(40)), $this->stated($key, $shared));
        $renewed = $this->tokenAddress($this->renewForm($client, $signedIn['refreshToken']), $this->stated($key, $shared));
        $this->withServerVariables(['REMOTE_ADDR' => $shared]);
        $straight = $this->tokenAddress($this->renewForm($client, Str::random(40)));

        $junk->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
        $renewed->assertStatus(200)->assertJsonPath('token_type', 'Bearer');
        $straight->assertStatus(429)->assertJsonPath('error', 'slow_down');
    }

    public function test_no_client_secret_renewal_value_or_key_sent_is_in_an_event_a_log_line_or_an_answer(): void
    {
        $this->settings->set(RateLimitSettings::failuresPerMinute(RateLimitClass::SignIn), 1);
        $this->stopTheClock();
        $log = new MemoryLogger;
        $this->swap(LoggerInterface::class, $log);
        [$client] = $this->frontend();
        $secret = Str::random(43);
        $renewal = Str::random(40);
        $notLive = 'mhk_notAKeyAtAll_'.Str::random(32);
        $wrong = ['client' => $client['client'], 'secret' => $secret, 'returnAddress' => $client['returnAddress']];
        $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:1e:'.bin2hex(random_bytes(2)).'::1']);

        $answers = [
            $this->tokenAddress($this->renewForm($wrong, $renewal)),
            $this->tokenAddress($this->renewForm($wrong, $renewal)),
            $this->tokenAddress($this->renewForm($client, $renewal), $this->stated($notLive, '2001:db8:b::1')),
        ];

        $answers[1]->assertStatus(429);
        foreach (['secret' => $secret, 'renewal value' => $renewal, 'key' => $notLive] as $what => $sent) {
            $this->assertSame(0, DB::table('security_events')->where('subject', 'like', '%'.$sent.'%')->count(), "A sent {$what} is in the security events.");
            $this->assertSame(0, DB::table('log_entries')->where(static fn (Builder $query): Builder => $query->where('message', 'like', '%'.$sent.'%')->orWhere('context', 'like', '%'.$sent.'%'))->count(), "A sent {$what} is in the stored log.");
            $this->assertFalse(str_contains((string) json_encode($log->entries(), JSON_PARTIAL_OUTPUT_ON_ERROR), $sent), "A sent {$what} is in a log line.");
            foreach ($answers as $answer) {
                $this->assertFalse(str_contains((string) $answer->getContent().json_encode($answer->headers->all()), $sent), "A sent {$what} is in an answer.");
            }
        }
    }

    public function test_a_client_secret_kept_under_a_slow_hash_is_answered_invalid_client_with_no_slow_check(): void
    {
        $client = $this->callers->client();
        $signedIn = $this->callers->signedIn(client: $client);
        $hasher = new CountingHasher($this->app->make('hash')->driver());
        $slow = $hasher->make($client['secret']);
        $stored = $client['client'];
        DB::transaction(static function () use ($stored, $slow): void {
            $stored->setRawAttributes([...$stored->getAttributes(), 'secret' => $slow]);
            $stored->save();
        });
        $this->swap(Hasher::class, $hasher);
        $this->app->forgetInstance(AuthorizationServer::class);
        $checks = $hasher->checks;

        $refused = $this->tokenAddress($this->renewForm($client, $signedIn['refreshToken']));

        $refused->assertStatus(401)->assertJsonPath('error', 'invalid_client');
        $this->assertSame($checks, $hasher->checks, 'No slow check is made of a client secret.');
    }

    public function test_one_session_over_its_brake_is_refused_in_oauth_terms_and_its_value_stays_good(): void
    {
        // The fixture's own exchange is the session's first count, the renewal its second.
        $this->settings->set(RateLimitSettings::perTarget(RateLimitClass::SignIn), 2);
        $client = $this->callers->client();
        $signedIn = $this->callers->signedIn(client: $client);
        $renewed = $this->tokenAddress($this->renewForm($client, $signedIn['refreshToken']));
        $renewed->assertStatus(200);

        $braked = $this->tokenAddress($this->renewForm($client, (string) $renewed->json('refresh_token')));

        $braked->assertStatus(429)->assertJsonPath('error', 'slow_down');
        $this->assertGreaterThan(0, (int) $braked->headers->get('Retry-After'));
        $this->assertNull($this->stored($signedIn['session'])->ended_at);
        $this->travel(61)->seconds();
        $this->tokenAddress($this->renewForm($client, (string) $renewed->json('refresh_token')))->assertStatus(200);
    }

    public function test_the_brake_on_one_session_counts_a_call_the_token_address_refuses_after_its_rollback(): void
    {
        LimiterStore::use($this->app, 'database');
        // The fixture's own exchange is the session's first count; each refused renewal is one more.
        $this->settings->set(RateLimitSettings::perTarget(RateLimitClass::SignIn), 3);
        $client = $this->callers->client();
        $signedIn = $this->callers->signedIn(client: $client);
        $this->app->make(SuspensionRepository::class)->suspend($signedIn['person'], 'For the test.', ActedBy::person($this->people->person()));

        $this->tokenAddress($this->renewForm($client, $signedIn['refreshToken']))->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
        $this->tokenAddress($this->renewForm($client, $signedIn['refreshToken']))->assertStatus(400);
        $braked = $this->tokenAddress($this->renewForm($client, $signedIn['refreshToken']));

        $braked->assertStatus(429)->assertJsonPath('error', 'slow_down');
    }

    public function test_the_authorization_address_refuses_a_browser_past_the_limit(): void
    {
        $this->settings->set(RateLimitSettings::perSource(RateLimitClass::SignIn), 2);
        $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:6:'.bin2hex(random_bytes(2)).'::1']);
        $client = $this->callers->client();
        [, $challenge] = $this->pkce();
        $address = $this->authorizeAddress($client, $challenge, 'state-'.Str::random(16));
        $sessionsBefore = DB::table('sessions')->count();

        $this->get($address)->assertStatus(302);
        $this->get($address)->assertStatus(302);
        $limited = $this->get($address);

        $limited->assertStatus(429)->assertJsonPath('error', 'slow_down');
        $this->assertGreaterThan(0, (int) $limited->headers->get('Retry-After'));
        $this->assertNull($limited->headers->getCookies()[0] ?? null, 'No browser session is opened for a refused call.');
        $this->assertLessThanOrEqual($sessionsBefore + 2, DB::table('sessions')->count());
    }

    public function test_a_signed_in_browser_sent_with_prompt_is_refused_and_stays_signed_in(): void
    {
        $client = $this->callers->client();
        $session = $this->callers->signedIn(client: $client)['session'];
        [, $challenge] = $this->pkce();
        $state = 'state-'.Str::random(16);
        $browser = $this->signedInBrowser($session);

        $prompted = $browser->get($this->authorizeAddress($client, $challenge, $state, ['prompt' => 'login']));

        $prompted->assertStatus(400)->assertJsonPath('error', 'invalid_request');
        $this->assertNull($this->stored($session)->ended_at);
        // Signed out, the browser would now be sent to the sign-in page and get no code.
        $this->codeFrom($browser->get($this->authorizeAddress($client, $challenge, $state)), $client['returnAddress'], $state);
    }

    public function test_a_removed_client_can_exchange_nothing_renew_nothing_and_its_tokens_are_refused(): void
    {
        $signedIn = $this->callers->signedIn();
        $client = ['client' => $signedIn['client'], 'secret' => $signedIn['secret'], 'returnAddress' => $signedIn['client']->redirect_uris[0]];

        $this->app->make(ClientService::class)->remove($signedIn['client']);

        $this->callOperation('GET', '/api/v1/tokens/current', headers: $signedIn['headers'])->assertStatus(401);
        $this->tokenAddress($this->renewForm($client, $signedIn['refreshToken']))->assertStatus(401)->assertJsonPath('error', 'invalid_client');
        [, $challenge] = $this->pkce();
        $this->signedInBrowser($signedIn['session'])->get($this->authorizeAddress($client, $challenge, 'state-'.Str::random(16)))
            ->assertStatus(401)->assertJsonPath('error', 'invalid_client');
    }

    public function test_a_client_cannot_take_a_token_for_itself_with_its_secret_alone(): void
    {
        $client = $this->callers->client();

        $response = $this->tokenAddress([
            'grant_type' => 'client_credentials',
            'client_id' => $client['client']->public_id,
            'client_secret' => $client['secret'],
            'scope' => 'everything',
        ]);

        $response->assertStatus(400)->assertJsonPath('error', 'unauthorized_client');
        $this->assertNull($response->json('access_token'));
    }

    /**
     * Stop the clock at the start of a minute, so a minute's count of failures is read whole.
     */
    private function stopTheClock(): void
    {
        $this->travelTo(now()->addMinute()->startOfMinute());
        $this->freezeTime();
    }

    /**
     * How many failures of the sign-in class the limiter holds against an address in this minute, read by
     * the key the limiter keeps them under.
     *
     * @param  string  $address  The address, an IPv6 one counted by its /64.
     */
    private function failures(string $address): int
    {
        $key = 'rateLimit:'.RateLimitClass::SignIn->value.'Failures:address:'.hash('sha256', SourceLimiter::countedAs($address)).':'.intdiv(now()->getTimestamp(), 60);

        return (int) $this->app->make(CacheFactory::class)->store(is_string($store = config('cache.limiter')) ? $store : null)->get($key, 0);
    }

    /**
     * A frontend registered as the server knows one: its client and the text of its key, which may state
     * an address.
     *
     * @return array{0: array{client: Client, secret: string, returnAddress: string}, 1: string}
     */
    private function frontend(): array
    {
        $given = FrontendCredentials::fresh();
        $returnAddress = 'https://frontend-'.bin2hex(random_bytes(4)).'.example.org/signIn/return';
        $made = $this->app->make(FrontendFixture::class)->registered($given->clientId, $given->clientSecret, $given->frontendKey, $returnAddress);

        return [['client' => $made['client'], 'secret' => $given->clientSecret, 'returnAddress' => $returnAddress], $given->frontendKey];
    }

    /**
     * The headers a frontend sends at the token address for one browser.
     *
     * @param  string  $key  The frontend's key.
     * @param  string  $browser  The browser's address.
     * @return array<string, string>
     */
    private function stated(string $key, string $browser): array
    {
        return [KeyOnlyCallerIdentifier::KEY_HEADER => $key, TrustedCallerAddress::STATED_ADDRESS_HEADER => $browser];
    }

    /**
     * The test client, as a browser that has signed in to one session at the sign-in pages.
     *
     * @param  SignInSession  $session  The session.
     */
    private function signedInBrowser(SignInSession $session): static
    {
        return $this->actingAs($session, 'signIn');
    }

    /**
     * A verifier and its S256 challenge.
     *
     * @return array{0: string, 1: string}
     */
    private function pkce(): array
    {
        $verifier = Str::random(64);

        return [$verifier, rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=')];
    }

    /**
     * The authorization address a client sends a browser to.
     *
     * @param  array{client: Client, secret: string, returnAddress: string}  $client  The client.
     * @param  string  $challenge  The PKCE challenge.
     * @param  string  $state  The client's state.
     * @param  array<string, ?string>  $changes  Values to change, null to leave one out.
     */
    private function authorizeAddress(array $client, string $challenge, string $state, array $changes = []): string
    {
        $query = array_filter([
            'response_type' => 'code',
            'client_id' => $client['client']->public_id,
            'redirect_uri' => $client['returnAddress'],
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'state' => $state,
            'scope' => 'everything',
            ...$changes,
        ], static fn (?string $value): bool => $value !== null);

        return '/oauth/authorize?'.http_build_query($query);
    }

    /**
     * The code the authorization address sent the browser back with.
     *
     * @param  TestResponse<Response>  $response  The authorization address's answer.
     * @param  string  $returnAddress  Where it must send the browser.
     */
    private function codeFrom(TestResponse $response, string $returnAddress, string $state): string
    {
        $response->assertStatus(302);
        $location = (string) $response->headers->get('Location');
        $this->assertStringStartsWith($returnAddress.'?', $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $this->assertIsString($query['code'] ?? null);
        $this->assertSame($state, $query['state'] ?? null, 'The browser comes back with the state the client sent.');

        return $query['code'];
    }

    /**
     * A one-time code for a session, as its browser gets it from the authorization address.
     *
     * @param  array{client: Client, secret: string, returnAddress: string}  $client  The client.
     * @param  SignInSession  $session  The session the browser is signed in to.
     * @param  string  $challenge  The PKCE challenge.
     */
    private function codeFor(array $client, SignInSession $session, string $challenge): string
    {
        $state = 'state-'.Str::random(16);

        return $this->codeFrom($this->signedInBrowser($session)->get($this->authorizeAddress($client, $challenge, $state)), $client['returnAddress'], $state);
    }

    /**
     * Assert that a session's end, its latest change, was recorded as the token address's doing: the
     * system, at that call.
     *
     * @param  SignInSession  $session  The session.
     */
    private function assertEndedAtTheTokenAddress(SignInSession $session): void
    {
        $entry = DB::table('audit_entries')->where('record_type', 'signInSession')->where('record_public_id', $session->public_id)->where('action', 'updated')->orderByDesc('sequence')->first();
        $this->assertNotNull($entry);
        $this->assertSame(ActorType::System->value, $entry->actor_type);
        $this->assertSame(ActAtTokenAddress::CAUSE, $entry->cause);
        $this->assertSame(CredentialType::None->value, $entry->credential_type);
        $this->assertNull($entry->actor_person_id);
        $this->assertIsString($entry->request_id);
        $this->assertNotSame('', $entry->request_id);
        $this->assertSame('127.0.0.1', $entry->connection_address);
    }

    /**
     * The form that exchanges a code.
     *
     * @param  array{client: Client, secret: string, returnAddress: string}  $client  The client.
     * @param  string  $code  The code.
     * @param  string  $verifier  The PKCE verifier.
     * @return array<string, string>
     */
    private function codeForm(array $client, string $code, string $verifier): array
    {
        return [
            'grant_type' => 'authorization_code',
            'client_id' => $client['client']->public_id,
            'client_secret' => $client['secret'],
            'redirect_uri' => $client['returnAddress'],
            'code' => $code,
            'code_verifier' => $verifier,
        ];
    }

    /**
     * The form that renews a token.
     *
     * @param  array{client: Client, secret: string, returnAddress: string}  $client  The client.
     * @param  string  $refreshToken  The renewal value.
     * @return array<string, string>
     */
    private function renewForm(array $client, string $refreshToken): array
    {
        return [
            'grant_type' => 'refresh_token',
            'client_id' => $client['client']->public_id,
            'client_secret' => $client['secret'],
            'refresh_token' => $refreshToken,
        ];
    }
}
