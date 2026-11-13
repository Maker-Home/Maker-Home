<?php

declare(strict_types=1);

namespace Tests\Feature\SignIn;

use App\Contracts\CallerIdentifier;
use App\Contracts\People\Suspensions;
use App\Contracts\SignIn\SignInSessions;
use App\Enums\Catalogue\TokenScope;
use App\Enums\CredentialKind;
use App\Enums\SignIn\SignInSessionEnd;
use App\Support\Api\Caller;
use App\Support\Refusal;
use App\Support\SignIn\CurrentAccessToken;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Once;

/**
 * Who is calling (docs/design.md SSO-14, API-15, API-16, API-18, API-24, R54): Passport's guard checks a
 * bearer token, and the caller is the person through the token's live sign-in session. A token revoked,
 * a session ended, idle or past its age, a personal token past its end, and any token of a suspended
 * person are refused at the next call, though each signature is still good. A cookie is never a
 * credential.
 */
final class CallerIdentificationTest extends SignInTestCase
{
    public function test_a_token_names_its_person_through_its_session_with_its_scope(): void
    {
        $signedIn = $this->callers->signedIn();

        $caller = $this->identify($signedIn['headers']);

        $this->assertInstanceOf(Caller::class, $caller);
        $this->assertSame(CredentialKind::Token, $caller->credential);
        $this->assertSame($signedIn['person']->public_id, $caller->personId?->value);
        $this->assertSame($signedIn['session']->public_id, $caller->signInSessionId?->value);
        $this->assertSame([TokenScope::Everything], $caller->scopes);
    }

    public function test_a_personal_token_is_resolved_the_same_way_and_carries_its_own_scope(): void
    {
        $personal = $this->callers->withPersonalToken();

        $caller = $this->identify($personal['headers']);

        $this->assertInstanceOf(Caller::class, $caller);
        $this->assertSame(CredentialKind::PersonalToken, $caller->credential);
        $this->assertSame($personal['person']->public_id, $caller->personId?->value);
        $this->assertSame($personal['session']->public_id, $caller->signInSessionId?->value);
        $this->assertSame([TokenScope::PersonalToken], $caller->scopes);
    }

    public function test_a_revoked_token_is_refused_at_once_and_its_session_goes_on(): void
    {
        $signedIn = $this->callers->signedIn();

        $this->callOperation('DELETE', '/api/v1/tokens/current', headers: $signedIn['headers'])->assertStatus(204);

        $this->callOperation('GET', '/api/v1/tokens/current', headers: $signedIn['headers'])->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
        $this->assertNull($this->stored($signedIn['session'])->ended_at);
        $this->assertTrue((bool) DB::table('oauth_refresh_tokens')->join('oauth_access_tokens', 'oauth_access_tokens.id', '=', 'oauth_refresh_tokens.access_token_id')
            ->where('oauth_access_tokens.user_id', $signedIn['session']->public_id)->value('oauth_refresh_tokens.revoked'), 'Its renewal value is revoked with it.');
    }

    public function test_a_token_whose_session_has_ended_is_refused(): void
    {
        $signedIn = $this->callers->signedIn();

        $this->app->make(SignInSessions::class)->end($signedIn['session'], SignInSessionEnd::EndedByPerson);

        $this->callOperation('GET', '/api/v1/tokens/current', headers: $signedIn['headers'])->assertStatus(401);
    }

    public function test_a_suspended_persons_tokens_are_refused_from_the_moment_of_the_suspension(): void
    {
        $signedIn = $this->callers->signedIn();
        $personal = $this->callers->withPersonalToken($signedIn['person']);
        $this->callOperation('GET', '/api/v1/tokens/current', headers: $signedIn['headers'])->assertStatus(200);

        $this->app->make(Suspensions::class)->suspend($signedIn['person'], 'For the test.', $this->people->person());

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

        $this->assertNotNull($this->app->make(SignInSessions::class)->live($signedIn['session']->public_id), 'Each use starts the idle limit again (SEC-21).');
    }

    public function test_a_passport_cookie_identifies_nobody(): void
    {
        $signedIn = $this->callers->signedIn();

        $response = $this->withUnencryptedCookie('laravel_token', $signedIn['token'])->callOperation('GET', '/api/v1/tokens/current');

        $response->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
        $caller = $this->app->make(CallerIdentifier::class)->identify(Request::create('/api/v1/tokens/current', 'GET', [], ['laravel_token' => $signedIn['token']]));
        $this->assertInstanceOf(Caller::class, $caller);
        $this->assertTrue($caller->isNobody());
    }

    public function test_a_token_that_is_not_one_and_a_header_that_is_not_bearer_are_refused(): void
    {
        $this->assertInstanceOf(Refusal::class, $this->identify(['Authorization' => 'Bearer not-a-token']));
        $this->assertInstanceOf(Refusal::class, $this->identify(['Authorization' => 'Basic dXNlcjpwYXNz']));
    }

    public function test_each_good_call_stamps_its_session_as_used(): void
    {
        $signedIn = $this->callers->signedIn();
        $this->travel(600)->seconds();

        $this->callOperation('GET', '/api/v1/tokens/current', headers: $signedIn['headers'])->assertStatus(200);

        $this->assertSame(now()->utc()->format('Y-m-d H:i'), $this->app->make(SignInSessions::class)->lastUsedAt($signedIn['session'])->format('Y-m-d H:i'));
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
