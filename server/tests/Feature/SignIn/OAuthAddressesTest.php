<?php

declare(strict_types=1);

namespace Tests\Feature\SignIn;

use App\Contracts\SignIn\SignInSessions;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\SignIn\SignInFactor;
use App\Enums\SignIn\SignInSessionEnd;
use App\Models\SignIn\Client;
use App\Models\SignIn\SignInSession;
use App\Services\SignIn\ClientService;
use App\Support\RateLimits\RateLimitSettings;
use Database\Fixtures\CallerFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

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
        $session = $this->app->make(SignInSessions::class)->start($person, SignInFactor::Password, CallerFixture::DEVICE, CallerFixture::ADDRESS);
        $client = $this->callers->client();
        [$verifier, $challenge] = $this->pkce();

        $authorized = $this->signedInBrowser($session)->get($this->authorizeAddress($client, $challenge, 'state-'.Str::random(16)));
        $code = $this->codeFrom($authorized, $client['returnAddress']);
        $exchanged = $this->tokenAddress($this->codeForm($client, $code, $verifier));

        $exchanged->assertStatus(200)->assertJsonPath('token_type', 'Bearer');
        $this->assertSame('no-store', $exchanged->headers->get('Cache-Control'));
        $this->assertIsString($exchanged->json('refresh_token'));
        $this->assertSame($this->settings->integer('signInTokenSeconds'), $exchanged->json('expires_in'));
        $current = $this->callOperation('GET', '/api/v1/tokens/current', headers: ['Authorization' => 'Bearer '.$exchanged->json('access_token')]);
        $current->assertStatus(200)
            ->assertJsonPath('personId', $person->public_id)
            ->assertJsonPath('signInSessionId', $session->public_id)
            ->assertJsonPath('clientId', $client['client']->public_id)
            ->assertJsonPath('scope', 'everything')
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
        $scope = $browser->get($this->authorizeAddress($client, $challenge, $state, ['scope' => 'personalToken']));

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

    public function test_a_wrong_verifier_is_refused_and_gives_no_token(): void
    {
        $client = $this->callers->client();
        $session = $this->callers->signedIn(client: $client)['session'];
        [, $challenge] = $this->pkce();
        $code = $this->codeFrom($this->signedInBrowser($session)->get($this->authorizeAddress($client, $challenge, 'state-'.Str::random(16))), $client['returnAddress']);
        $tokensBefore = DB::table('oauth_access_tokens')->where('user_id', $session->public_id)->count();

        $response = $this->tokenAddress($this->codeForm($client, $code, Str::random(64)));

        $response->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
        $this->assertNull($response->json('access_token'));
        $this->assertSame($tokensBefore, DB::table('oauth_access_tokens')->where('user_id', $session->public_id)->count());
    }

    public function test_a_code_used_twice_is_refused_and_ends_the_session_and_its_tokens(): void
    {
        $client = $this->callers->client();
        $session = $this->callers->signedIn(client: $client)['session'];
        [$verifier, $challenge] = $this->pkce();
        $code = $this->codeFrom($this->signedInBrowser($session)->get($this->authorizeAddress($client, $challenge, 'state-'.Str::random(16))), $client['returnAddress']);
        $first = $this->tokenAddress($this->codeForm($client, $code, $verifier));
        $first->assertStatus(200);

        $second = $this->tokenAddress($this->codeForm($client, $code, $verifier));

        $second->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
        $stored = $this->stored($session);
        $this->assertNotNull($stored->ended_at);
        $this->assertSame(SignInSessionEnd::CodeReused, $stored->end_reason);
        $this->assertSame(1, $this->entries('signInSession', $session->public_id, 'updated'), 'The end is recorded through the audit path.');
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

        $again = $this->tokenAddress($this->renewForm($client, $signedIn['refreshToken']));

        $again->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
        $this->assertSame(SignInSessionEnd::RenewalReused, $this->stored($signedIn['session'])->end_reason);
        $this->callOperation('GET', '/api/v1/tokens/current', headers: ['Authorization' => 'Bearer '.$renewed->json('access_token')])->assertStatus(401);
        $this->tokenAddress($this->renewForm($client, (string) $renewed->json('refresh_token')))->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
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
    private function codeFrom(TestResponse $response, string $returnAddress): string
    {
        $response->assertStatus(302);
        $location = (string) $response->headers->get('Location');
        $this->assertStringStartsWith($returnAddress.'?', $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $this->assertIsString($query['code'] ?? null);
        $this->assertIsString($query['state'] ?? null);

        return $query['code'];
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
