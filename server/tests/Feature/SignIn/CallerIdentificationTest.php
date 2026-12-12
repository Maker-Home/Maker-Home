<?php

declare(strict_types=1);

namespace Tests\Feature\SignIn;

use App\Contracts\CallerIdentifier;
use App\Contracts\People\SuspensionRepository;
use App\Contracts\SignIn\SignInSessionRepository;
use App\Enums\Catalogue\TokenScope;
use App\Enums\CredentialType;
use App\Enums\SignIn\SignInSessionEnd;
use App\Models\SignIn\SignInSession;
use App\Services\SignIn\PassportCallerIdentifier;
use App\Support\ActedBy;
use App\Support\Api\Caller;
use App\Support\Refusal;
use App\Support\SignIn\CurrentAccessToken;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Once;
use Illuminate\Support\Str;
use Laravel\Passport\ApiTokenCookieFactory;
use Laravel\Passport\Guards\TokenGuard;
use Laravel\Passport\Passport;

/**
 * Who is calling (docs/design.md SSO-14, API-15, API-16, API-18, API-24, R54): Passport's guard checks a
 * bearer token, and the caller is the person through the token's live sign-in session. A token revoked,
 * a session ended, idle or past its age, a personal token past its end, and any token of a suspended
 * person are refused at the next call, though each signature is still good. A cookie is never a
 * credential, not even one the library's guard accepts, alone or beside an empty bearer token.
 */
final class CallerIdentificationTest extends SignInTestCase
{
    public function test_a_token_names_its_person_through_its_session_with_its_scope(): void
    {
        $signedIn = $this->callers->signedIn();

        $caller = $this->identify($signedIn['headers']);

        $this->assertInstanceOf(Caller::class, $caller);
        $this->assertSame(CredentialType::Token, $caller->credential);
        $this->assertSame($signedIn['person']->public_id, $caller->personId?->value);
        $this->assertSame($signedIn['session']->public_id, $caller->signInSessionId?->value);
        $this->assertSame([TokenScope::Everything], $caller->scopes);
    }

    public function test_a_personal_token_is_resolved_the_same_way_and_carries_the_scope_everything(): void
    {
        $personal = $this->callers->withPersonalToken();

        $caller = $this->identify($personal['headers']);

        $this->assertInstanceOf(Caller::class, $caller);
        $this->assertSame(CredentialType::PersonalToken, $caller->credential);
        $this->assertSame($personal['person']->public_id, $caller->personId?->value);
        $this->assertSame($personal['session']->public_id, $caller->signInSessionId?->value);
        $this->assertSame([TokenScope::Everything], $caller->scopes, 'It carries everything, as a browser\'s token does.');
    }

    public function test_a_revoked_token_is_refused_at_once_and_its_session_goes_on(): void
    {
        $signedIn = $this->callers->signedIn();

        $this->callOperation('DELETE', '/api/v1/tokens/current', headers: $signedIn['headers'])->assertStatus(204);

        $this->callOperation('GET', '/api/v1/tokens/current', headers: $signedIn['headers'])->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
        $this->assertNull($this->stored($signedIn['session'])->ended_at);
        $this->assertSame(0, DB::table('oauth_refresh_tokens')->join('oauth_access_tokens', 'oauth_access_tokens.id', '=', 'oauth_refresh_tokens.access_token_id')
            ->where('oauth_access_tokens.user_id', $signedIn['session']->public_id)->count(), 'Its renewal value goes with it.');
    }

    public function test_a_token_whose_session_has_ended_is_refused(): void
    {
        $signedIn = $this->callers->signedIn();

        $this->app->make(SignInSessionRepository::class)->end($signedIn['session'], SignInSessionEnd::EndedByPerson);

        $this->callOperation('GET', '/api/v1/tokens/current', headers: $signedIn['headers'])->assertStatus(401);
    }

    public function test_a_suspended_persons_tokens_are_refused_from_the_moment_of_the_suspension(): void
    {
        $signedIn = $this->callers->signedIn();
        $personal = $this->callers->withPersonalToken($signedIn['person']);
        $this->callOperation('GET', '/api/v1/tokens/current', headers: $signedIn['headers'])->assertStatus(200);

        $this->app->make(SuspensionRepository::class)->suspend($signedIn['person'], 'For the test.', ActedBy::person($this->people->person()));

        $this->callOperation('GET', '/api/v1/tokens/current', headers: $signedIn['headers'])->assertStatus(401);
        $this->callOperation('GET', '/api/v1/tokens/current', headers: $personal['headers'])->assertStatus(401);
    }

    public function test_a_session_idle_past_its_limit_and_a_personal_token_past_its_end_are_refused(): void
    {
        $this->settings->set('signInIdleSeconds', 3600);
        $this->settings->set('personalTokenSeconds', 3600);
        $signedIn = $this->callers->signedIn();
        $personal = $this->callers->withPersonalToken();

        $this->travel(3601)->seconds();

        $this->assertInstanceOf(Refusal::class, $this->identify($signedIn['headers']));
        $this->assertInstanceOf(Refusal::class, $this->identify($personal['headers']));
    }

    public function test_a_used_session_stays_live_past_the_idle_limit_counted_from_when_it_was_made(): void
    {
        $signedIn = $this->callers->signedIn();
        $this->settings->set('signInIdleSeconds', 3600);
        $this->travel(3000)->seconds();
        $this->assertInstanceOf(Caller::class, $this->identify($signedIn['headers']));

        $this->travel(3000)->seconds();

        $this->assertNotNull($this->app->make(SignInSessionRepository::class)->findLive($signedIn['session']->public_id), 'Each use starts the idle limit again (SEC-21).');
    }

    public function test_a_cookie_the_librarys_guard_accepts_identifies_nobody_alone_or_beside_an_empty_bearer(): void
    {
        $signedIn = $this->callers->signedIn();
        $csrf = Str::random(40);
        $encrypter = $this->app->make(Encrypter::class);
        $made = $this->app->make(ApiTokenCookieFactory::class)->make($signedIn['session']->public_id, $csrf);
        $cookie = [Passport::cookie() => $encrypter->encrypt(CookieValuePrefix::create(Passport::cookie(), $encrypter->getKey()).$made->getValue(), false)];
        $alone = Request::create('/api/v1/tokens/current', 'GET', [], $cookie, [], ['HTTP_X_CSRF_TOKEN' => $csrf]);
        $guard = $this->app->make('auth')->guard(PassportCallerIdentifier::GUARD);
        $this->assertInstanceOf(TokenGuard::class, $guard);
        $guard->setRequest($alone);
        $guard->forgetUser();
        $this->assertInstanceOf(SignInSession::class, $guard->user(), 'The library\'s guard takes this cookie for the session.');
        $besideEmptyBearer = Request::create('/api/v1/tokens/current', 'GET', [], $cookie, [], ['HTTP_X_CSRF_TOKEN' => $csrf, 'HTTP_AUTHORIZATION' => 'Bearer ,']);

        Once::flush();
        $nobody = $this->app->make(CallerIdentifier::class)->identify($alone);
        Once::flush();
        $refused = $this->app->make(CallerIdentifier::class)->identify($besideEmptyBearer);

        $this->assertInstanceOf(Caller::class, $nobody);
        $this->assertTrue($nobody->isNobody());
        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame('noCredential', $refused->code->value);
        $this->withCredentials()->withUnencryptedCookies($cookie)
            ->callOperation('GET', '/api/v1/tokens/current', headers: ['X-CSRF-TOKEN' => $csrf, 'Authorization' => 'Bearer ,'])
            ->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
    }

    public function test_an_authorization_header_with_no_bearer_token_in_it_is_refused(): void
    {
        $this->assertInstanceOf(Refusal::class, $this->identify(['Authorization' => 'Bearer ,']));
        $this->assertInstanceOf(Refusal::class, $this->identify(['Authorization' => 'Bearer ']));
        $this->assertInstanceOf(Refusal::class, $this->identify(['Authorization' => '']));
    }

    public function test_a_token_that_is_not_one_and_a_header_that_is_not_bearer_are_refused(): void
    {
        $this->assertInstanceOf(Refusal::class, $this->identify(['Authorization' => 'Bearer not-a-token']));
        $this->assertInstanceOf(Refusal::class, $this->identify(['Authorization' => 'Basic dXNlcjpwYXNz']));
    }

    public function test_each_good_call_stamps_its_session_as_used(): void
    {
        $signedIn = $this->callers->signedIn(secondFactor: false);
        $this->travel(600)->seconds();

        $this->callOperation('GET', '/api/v1/tokens/current', headers: $signedIn['headers'])->assertStatus(200);

        $this->assertSame(now()->utc()->format('Y-m-d H:i'), $this->app->make(SignInSessionRepository::class)->getLastUsedAt($signedIn['session'])->format('Y-m-d H:i'));
        $this->assertSame(1, $this->entries('signInSession', $signedIn['session']->public_id, 'created'));
        $this->assertSame(0, $this->entries('signInSession', $signedIn['session']->public_id, 'updated'), 'A use writes no audit entry.');
    }

    public function test_the_current_token_is_kept_on_the_request_for_the_operations_about_it(): void
    {
        $signedIn = $this->callers->signedIn();
        $request = $this->request($signedIn['headers']);

        $this->app->make(CallerIdentifier::class)->identify($request);

        $token = CurrentAccessToken::of($request);
        $this->assertNotNull($token);
        $this->assertSame($signedIn['client']->public_id, $token->clientId);
        $this->assertSame($signedIn['session']->id, $token->session->id);
    }

    /**
     * Identify the caller of a request with some headers.
     *
     * @param  array<string, string>  $headers  The headers.
     */
    private function identify(array $headers): Caller|Refusal
    {
        Once::flush();

        return $this->app->make(CallerIdentifier::class)->identify($this->request($headers));
    }

    /**
     * A request to the API with some headers.
     *
     * @param  array<string, string>  $headers  The headers.
     */
    private function request(array $headers): Request
    {
        $request = Request::create('/api/v1/tokens/current', 'GET');
        foreach ($headers as $name => $value) {
            $request->headers->set($name, $value);
        }

        return $request;
    }
}
