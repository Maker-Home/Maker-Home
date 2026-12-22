<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\ApiClient\ApiClient;
use App\ApiClient\ApiTransport;
use App\ApiClient\Health;
use App\ApiClient\Refusal;
use App\Http\Middleware\ContentSecurityHeaders;
use App\Http\Middleware\StartBrowserSession;
use App\Services\Api\BrowserHandle;
use App\Services\SignIn\LinkPages;
use App\Services\SignIn\SessionSignInStore;
use App\Services\SignIn\SignInFlow;
use App\Support\FrontendWiring;
use App\Support\SignIn\PendingSignIn;
use App\Support\SignIn\TokenGrant;
use Illuminate\Cache\CacheManager;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Client\Request as SentRequest;
use Illuminate\Session\SessionManager;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\ScriptedApi;
use Tests\TestCase;

/**
 * Signing in on the frontend's own form through the whole application, with the server's first-party
 * operations scripted from the contract and its token address faked (docs/design.md API-13, API-14,
 * SEC-19, D199): the form, a password passed on, the code asked for and exchanged, the second factor's
 * step, each refusal, the finish and the silent finish, signing out, and the token's renewal. The return
 * address stated to the server is the frontend's own listed address, whatever Host a request names
 * (API-17), and each address the browser is sent to on the frontend is a path.
 */
final class SignInOnTheFrontendTest extends TestCase
{
    private const string TOKEN_URL = 'https://api.mh.test/oauth/token';

    private const string PASSWORDS = '/api/v1/frontendSignIns/passwords';

    private const string CODES = '/api/v1/frontendSignIns/codes';

    /** The passkey's challenge, which the sign-in page asks for each time it is drawn. */
    private const string PASSKEY_CHALLENGES = '/api/v1/frontendSignIns/passkeyChallenges';

    private const string SIGN_OUTS = '/api/v1/frontendSignIns/signOuts';

    private const string CURRENT_TOKEN = '/api/v1/tokens/current';

    /** The sign-in session the token held here belongs to, which signing out ends first. */
    private const string TOKENS_SESSION = '/api/v1/people/PersonId/signInSessions/SignInSe';

    /** The handle the browser holds before. */
    private const string HANDLE = 'aBrowserHandleOfFortyLettersAndDigits123';

    /** The handle an answer gives. */
    private const string NEW_HANDLE = 'aNewBrowserHandleOfFortyLettersAndDig456';

    private const array ISSUED = ['code' => 'theCode', 'secondFactorSetUpDue' => false];

    private ScriptedApi $api;

    public function test_the_form_is_drawn_with_the_passkey_first_the_password_and_the_two_links_and_asks_only_for_a_challenge(): void
    {
        $page = $this->get('/sign-in?returnTo=/admin');

        $page->assertOk()->assertSee('data-testid="signInForm"', false)->assertSee('action="http://localhost/sign-in/password"', false);
        $page->assertSeeInOrder(['Sign in with a passkey', 'or', 'Email address', 'Password', 'Sign in', 'Forgot your password?', 'Email me a sign-in link']);
        $page->assertSee('action="http://localhost/sign-in/passkey" data-mh-passkey="signIn"', false)->assertSee('data-mh-passkey-options="', false);
        $page->assertSee('/assets/passkey.js?v=', false)->assertSee('data-testid="passkeyNeedsScript"', false);
        $this->assertMatchesRegularExpression('#<button type="submit" class="btn btn-primary w-100" disabled data-mh-passkey-button data-testid="passkeySignInButton">#', (string) $page->getContent(), 'The passkey\'s button is drawn disabled, for the script to enable.');
        $page->assertSee('autocomplete="username webauthn"', false);
        $page->assertSee('href="/sign-in/link-request"', false)->assertSee('href="/sign-in/reset"', false);
        $page->assertDontSee('With a link sent to your email');
        $page->assertSee('type="password" class="form-control" id="signInPassword" name="password" value=""', false);
        $page->assertDontSee('type="email"', false);
        $page->assertDontSee('oauth/authorize');
        $page->assertSee('<title>Sign in · '.A::organization()['name'].'</title>', false);
        $this->assertStringContainsString('no-store', (string) $page->headers->get('Cache-Control'), 'A page that carries a passkey\'s challenge is not stored.');
        $this->assertSame('/admin', session('signIn.returnTo'));
        self::assertTheOneCookieNamesASession($page);
        $this->assertSame(['POST '.self::PASSKEY_CHALLENGES], array_map(static fn (array $call): string => $call['method'].' '.$call['path'], $this->api->callsBesideTheOrganization()), 'The page asks the server for its passkey\'s challenge, and nothing else.');
        Http::assertNothingSent();
    }

    public function test_a_page_reached_by_an_ip_address_offers_no_passkey_and_asks_for_no_challenge(): void
    {
        $page = $this->get('http://192.0.2.7/sign-in');

        $page->assertOk()->assertDontSee('Sign in with a passkey')->assertDontSee('data-mh-passkey=', false)->assertSee('Email address');
        $this->assertSame([], $this->api->callsTo('POST', self::PASSKEY_CHALLENGES));
    }

    public function test_a_passkey_signs_the_browser_in_with_no_second_factors_step_and_the_code_exchanged(): void
    {
        $this->fakeTokenUrl();
        $this->api->respondWithHeaders('POST', '/api/v1/frontendSignIns/passkeys', 200, ['state' => 'signedIn'], ['MH-Browser-Session' => self::NEW_HANDLE]);
        $this->api->respond('POST', self::CODES, 200, self::ISSUED);
        $this->get('/sign-in?returnTo=/admin/people');

        $signedIn = $this->withCookie(BrowserHandle::COOKIE, self::HANDLE)->post('/sign-in/passkey', ['answer' => '{"id":"theCredential"}']);

        $signedIn->assertStatus(303)->assertHeader('Location', '/admin/people');
        $this->assertSame('personToken', $this->app->make(SessionSignInStore::class)->grant()?->accessToken);
        $answer = $this->api->callsTo('POST', '/api/v1/frontendSignIns/passkeys')[0];
        $this->assertSame(['answer' => '{"id":"theCredential"}'], $answer['body'], 'The browser\'s answer is passed on as it came.');
        $this->assertSame(self::HANDLE, $answer['headers']['MH-Browser-Session']);
        $this->assertSame(self::NEW_HANDLE, $this->api->callsTo('POST', self::CODES)[0]['headers']['MH-Browser-Session'], 'The code is asked for the browser the sign-in named.');
        $this->assertStringNotContainsString('theCredential', (string) json_encode($this->app->make(Session::class)->all()), 'The answer is kept nowhere.');
    }

    public function test_a_refused_passkey_draws_the_page_again_with_the_servers_words_above_the_passkey_and_a_new_challenge(): void
    {
        $this->api->respond('POST', '/api/v1/frontendSignIns/passkeys', 422, ['error' => ['code' => 'signInRefused', 'message' => 'That passkey did not sign you in. Try again, or sign in with your email address.', 'devMessage' => 'Refused.', 'fields' => ['passkey' => 'That passkey did not sign you in. Try again, or sign in with your email address.']]]);

        $again = $this->post('/sign-in/passkey', ['answer' => '{"id":"theCredential"}']);

        $again->assertStatus(422)->assertSee('data-testid="passkeySignInError"', false)->assertSee('data-code="signInRefused"', false);
        $this->assertSame(1, substr_count((string) $again->getContent(), 'That passkey did not sign you in.'), 'The sentence is drawn once.');
        $again->assertSeeInOrder(['data-testid="passkeySignInError"', 'Sign in with a passkey', 'Email address'], false);
        $this->assertCount(1, $this->api->callsTo('POST', self::PASSKEY_CHALLENGES), 'The page drawn again asks for a new challenge.');
        $this->assertNull(session(SessionSignInStore::GRANT));
    }

    public function test_a_passkey_held_back_is_the_servers_words_with_its_status(): void
    {
        $this->api->respond('POST', '/api/v1/frontendSignIns/passkeys', 429, self::refusal('overLimit', 'Too many tries with a passkey from here. Wait a moment, then try again.'));

        $this->post('/sign-in/passkey', ['answer' => '{"id":"theCredential"}'])->assertStatus(429)->assertSee('data-code="overLimit"', false)->assertSee('Too many tries with a passkey from here.');
    }

    public function test_a_person_already_signed_in_goes_on_to_the_page_asked_for(): void
    {
        $this->withSession([SessionSignInStore::GRANT => (new TokenGrant('personToken', 'renewal', time() + 600))->toArray()]);

        $this->get('/sign-in?returnTo=/admin')->assertRedirect('/admin');
        $this->get('/sign-in?returnTo=//elsewhere.example')->assertRedirect('/');
        $this->get('/sign-in')->assertRedirect('/portal');
    }

    public function test_a_password_signs_the_browser_in_with_a_code_exchanged_at_the_token_address_under_a_new_session_id(): void
    {
        $this->fakeTokenUrl();
        $this->api->respondWithHeaders('POST', self::PASSWORDS, 200, ['state' => 'signedIn'], ['MH-Browser-Session' => self::NEW_HANDLE]);
        $this->api->respond('POST', self::CODES, 200, self::ISSUED);
        $before = $this->sessionId($this->get('/sign-in?returnTo=/admin/people'));

        $signedIn = $this->withCookie('__Host-mhSession', $before)->withCookie(BrowserHandle::COOKIE, self::HANDLE)
            ->post('http://forged.example/sign-in/password', ['address' => 'someone@example.org', 'password' => 'thePassword']);

        $signedIn->assertStatus(303)->assertHeader('Location', '/admin/people');
        $this->assertNotSame($before, $this->sessionId($signedIn), 'The session id is replaced at sign-in.');
        $this->assertSame('personToken', $this->app->make(SessionSignInStore::class)->grant()?->accessToken);
        $this->assertNull(session('signIn.returnTo'), 'The page to go back to is used once.');
        $this->assertSame(self::NEW_HANDLE, $this->handleCookie($signedIn)?->getValue());
        $password = $this->api->callsTo('POST', self::PASSWORDS)[0];
        $this->assertSame(['address' => 'someone@example.org', 'password' => 'thePassword'], $password['body']);
        $this->assertSame(self::HANDLE, $password['headers']['MH-Browser-Session']);
        $code = $this->api->callsTo('POST', self::CODES)[0];
        $this->assertSame(self::NEW_HANDLE, $code['headers']['MH-Browser-Session'], 'The code is asked for the browser the sign-in named.');
        $this->assertIsArray($code['body']);
        $this->assertSame('http://localhost/sign-in/return', $code['body']['redirectUri'], 'The listed address, never the Host the request named.');
        $challenge = $code['body']['codeChallenge'];
        Http::assertSent(static function (SentRequest $request) use ($challenge): bool {
            return $request->url() === self::TOKEN_URL
                && $request['grant_type'] === 'authorization_code'
                && $request['code'] === 'theCode'
                && $request['redirect_uri'] === 'http://localhost/sign-in/return'
                && is_string($request['code_verifier']) && (new PendingSignIn($request['code_verifier']))->challenge() === $challenge
                && $request['client_secret'] === getenv('MH_CLIENT_SECRET')
                && $request->header('MH-Integration-Key') === [(string) getenv('MH_FRONTEND_KEY')];
        });
    }

    public function test_a_password_with_a_second_factor_to_give_goes_to_the_steps_page_and_signs_nobody_in(): void
    {
        $this->api->respondWithHeaders('POST', self::PASSWORDS, 200, ['state' => 'secondFactorNeeded'], ['MH-Browser-Session' => self::NEW_HANDLE]);

        $step = $this->post('/sign-in/password', ['address' => 'someone@example.org', 'password' => 'thePassword']);

        $step->assertStatus(303)->assertRedirect('/sign-in/second-factor?step=signIn');
        $this->assertSame(self::NEW_HANDLE, $this->handleCookie($step)?->getValue());
        $this->assertNull(session(SessionSignInStore::GRANT));
        $this->assertSame([], $this->api->callsTo('POST', self::CODES));
    }

    public function test_a_temporary_password_keeps_the_link_it_opened_and_goes_to_the_new_password_or_the_links_step_first(): void
    {
        foreach ([[false, '/sign-in/new-password'], [true, '/sign-in/second-factor?step=link']] as [$factorFirst, $next]) {
            $link = ['type' => 'passwordReset', 'name' => 'Sam Sample', 'signInAddress' => 'someone@example.org', 'replaces' => null, 'minPasswordLength' => 8, 'suggestedPasswordLength' => 15,
                'secondFactorFirst' => $factorFirst, 'address' => null, 'messagesMove' => false, 'openingId' => 'OpeningI'];
            $this->api->respondWithHeaders('POST', self::PASSWORDS, 200, ['state' => 'newPasswordNeeded', 'link' => $link], ['MH-Browser-Session' => self::NEW_HANDLE]);

            $answer = $this->post('/sign-in/password', ['address' => 'someone@example.org', 'password' => 'k7mtw3hzr9cxv2pq']);

            $answer->assertStatus(303)->assertRedirect($next);
            $this->assertSame('OpeningI', session(LinkPages::OPENED.'.openingId'), 'The link is kept as an opened link is.');
            $this->assertNull(session(SessionSignInStore::GRANT));
            $this->assertSame([], $this->api->callsTo('POST', self::CODES));
            $this->assertStringNotContainsString('k7mtw3hzr9cxv2pq', (string) json_encode($this->app->make(Session::class)->all()));
        }
        $this->get('/sign-in/new-password')->assertOk()->assertSee('Choose a new password')->assertSee('This sets the password of Sam Sample, someone@example.org.')->assertSee('value="OpeningI"', false);
    }

    public function test_a_refused_password_draws_the_form_again_with_the_servers_words_the_address_and_no_password(): void
    {
        $this->api->respond('POST', self::PASSWORDS, 422, self::refusal('signInRefused', 'That address and password do not go together. Try again, or sign in with a link.'));

        $again = $this->post('/sign-in/password', ['address' => 'someone@example.org', 'password' => 'theWrongPassword']);

        $again->assertStatus(422)->assertSee('data-testid="signInError"', false)->assertSee('data-code="signInRefused"', false);
        $again->assertSee('That address and password do not go together. Try again, or sign in with a link.');
        $again->assertSee('value="someone@example.org"', false);
        $again->assertDontSee('theWrongPassword');
        $this->assertNull(session(SessionSignInStore::GRANT));
    }

    public function test_a_refused_password_draws_the_servers_sentence_once_where_its_field_repeats_it(): void
    {
        $sentence = 'That address and password do not go together. Try again, or sign in with a link.';
        $this->api->respond('POST', self::PASSWORDS, 422, ['error' => ['code' => 'signInRefused', 'message' => $sentence, 'devMessage' => 'Refused.', 'fields' => ['password' => $sentence]]]);

        $again = $this->post('/sign-in/password', ['address' => 'someone@example.org', 'password' => 'theWrongPassword']);

        $again->assertStatus(422)->assertSee('data-testid="signInError"', false);
        $this->assertSame(1, substr_count((string) $again->getContent(), $sentence), 'The sentence is drawn once.');
    }

    public function test_a_wait_is_the_servers_words_with_its_status(): void
    {
        $this->api->respond('POST', self::PASSWORDS, 429, self::refusal('overLimit', 'Too many tries. Wait 30 seconds, then try again.'));

        $this->post('/sign-in/password', ['address' => 'someone@example.org', 'password' => 'p'])
            ->assertStatus(429)->assertSee('data-code="overLimit"', false)->assertSee('Wait 30 seconds');
    }

    public function test_a_key_that_may_not_pass_sign_ins_on_is_the_plain_page_that_says_what_mends_it(): void
    {
        $this->api->respond('POST', self::PASSWORDS, 403, ['error' => ['code' => 'permissionMissing', 'message' => 'You may not do that.', 'devMessage' => 'Not held.', 'fields' => new \stdClass, 'permission' => 'system.signIn.pass']]);

        $page = $this->post('/sign-in/password', ['address' => 'someone@example.org', 'password' => 'p']);

        $page->assertStatus(503)->assertSee('data-refusal="keyMayNotSignIn"', false)->assertSee('data-testid="keyMayNotSignIn"', false);
        $page->assertSee('mh client add-key')->assertSee('Tell whoever runs this site.');
    }

    public function test_a_password_whose_answer_was_lost_says_to_sign_in_again_and_asks_nothing_more(): void
    {
        $this->api->respond('POST', self::PASSWORDS, 500, self::refusal('unexpected', 'It may have gone through.'));

        $page = $this->withCookie(BrowserHandle::COOKIE, self::HANDLE)->post('/sign-in/password', ['address' => 'someone@example.org', 'password' => 'p']);

        $page->assertStatus(503)->assertSee('data-refusal="answerLost"', false)->assertSee('Sign in again.');
        $this->assertSame([], $this->api->callsTo('POST', self::CODES), 'The handle the browser holds is not the one a lost sign-in gave, so nothing is looked for.');
        $this->assertNull(session(SessionSignInStore::GRANT));
    }

    public function test_a_person_who_is_to_set_up_a_second_factor_is_sent_there_with_the_page_kept_for_after(): void
    {
        $this->fakeTokenUrl();
        $this->api->respond('POST', self::CODES, 200, ['code' => 'theCode', 'secondFactorSetUpDue' => true]);
        $this->get('/sign-in?returnTo=/admin');

        $this->withCookie(BrowserHandle::COOKIE, self::HANDLE)->get('/sign-in/finish')->assertStatus(303)->assertHeader('Location', '/portal/security/sign-in');

        $this->assertSame('/admin', session('signIn.afterSetUp'));
    }

    public function test_the_finish_of_a_browser_signed_in_at_the_server_goes_to_the_page_kept(): void
    {
        $this->fakeTokenUrl();
        $this->api->respond('POST', self::CODES, 200, self::ISSUED);
        $this->get('/sign-in?returnTo=/portal/badge');

        $this->withCookie(BrowserHandle::COOKIE, self::HANDLE)->get('http://forged.example/sign-in/finish')->assertStatus(303)->assertHeader('Location', '/portal/badge');

        $code = $this->api->callsTo('POST', self::CODES)[0];
        $this->assertSame(self::HANDLE, $code['headers']['MH-Browser-Session']);
        $this->assertIsArray($code['body']);
        $this->assertSame('http://localhost/sign-in/return', $code['body']['redirectUri'], 'The listed address, never the Host the request named.');
        Http::assertSent(static fn (SentRequest $request): bool => $request['redirect_uri'] === 'http://localhost/sign-in/return');
        $this->assertSame('personToken', $this->app->make(SessionSignInStore::class)->grant()?->accessToken);
    }

    public function test_the_finish_of_a_browser_not_signed_in_shows_the_form_and_one_the_server_cannot_finish_says_so(): void
    {
        $this->api->respond('POST', self::CODES, 401, self::refusal('signInNeeded', 'Sign in first.'));
        $this->api->respond('POST', self::CODES, 503, self::refusal('unavailable', 'Not now.'));

        $this->withCookie(BrowserHandle::COOKIE, self::HANDLE)->get('http://forged.example/sign-in/finish')->assertStatus(303)->assertHeader('Location', '/sign-in');
        $this->withCookie(BrowserHandle::COOKIE, self::HANDLE)->get('/sign-in/finish')->assertStatus(503)->assertSee('data-refusal="unavailable"', false);
        Http::assertNothingSent();
    }

    public function test_the_finish_of_a_browser_that_holds_no_handle_asks_the_server_nothing_and_shows_the_form(): void
    {
        $this->get('/sign-in/finish')->assertStatus(303)->assertHeader('Location', '/sign-in');
        $this->get('/sign-in/second-factor?step=signIn')->assertStatus(303)->assertHeader('Location', '/sign-in');

        $this->assertSame([], $this->api->calls, 'Nothing can wait at the server for a browser with no handle, so no session is opened there.');
    }

    public function test_a_code_the_token_address_refuses_signs_nobody_in(): void
    {
        Http::fake([self::TOKEN_URL => Http::response(['error' => 'invalid_grant', 'error_description' => 'The code was used.'], 400)]);
        $this->api->respond('POST', self::CODES, 200, self::ISSUED);

        $this->withCookie(BrowserHandle::COOKIE, self::HANDLE)->get('/sign-in/finish')->assertStatus(400)->assertSee('data-refusal="refused"', false);
        $this->assertNull(session(SessionSignInStore::GRANT));
    }

    public function test_the_registered_return_address_has_nothing_to_finish_and_calls_nothing(): void
    {
        $this->assertSame(SignInFlow::RETURN_PATH, route('signIn.return', [], false), 'The return address the flow states is the route\'s own path.');
        $this->get('/sign-in/return?code=aCode&state=aState')->assertOk()->assertSee('data-testid="nothingToFinish"', false)->assertSee('Nothing to finish');

        $this->assertSame([], $this->api->callsBesideTheOrganization());
        Http::assertNothingSent();
    }

    public function test_a_page_asked_for_by_a_browser_whose_handle_is_still_signed_in_is_finished_silently(): void
    {
        $this->fakeTokenUrl();
        $this->api->respond('POST', self::CODES, 200, self::ISSUED);

        $this->withCookie(BrowserHandle::COOKIE, self::HANDLE)->get('/portal?view=all')->assertStatus(303)->assertHeader('Location', '/portal?view=all');

        $this->assertSame('personToken', $this->app->make(SessionSignInStore::class)->grant()?->accessToken);
    }

    public function test_a_browser_with_no_handle_is_sent_to_the_form_and_nothing_is_asked(): void
    {
        $this->get('http://forged.example/portal')->assertHeader('Location', '/sign-in?returnTo=%2Fportal');

        $this->assertSame([], $this->api->callsBesideTheOrganization());
    }

    public function test_a_browser_whose_handle_is_not_signed_in_is_sent_to_the_form(): void
    {
        $this->api->respond('POST', self::CODES, 401, self::refusal('signInNeeded', 'Sign in first.'));

        $this->withCookie(BrowserHandle::COOKIE, self::HANDLE)->get('/portal')->assertHeader('Location', '/sign-in?returnTo=%2Fportal');

        Http::assertNothingSent();
    }

    public function test_a_handle_the_server_answered_as_not_signed_in_is_not_asked_about_again_by_the_pages_after(): void
    {
        $this->fakeTokenUrl();
        $this->api->respond('POST', self::CODES, 401, self::refusal('signInNeeded', 'Sign in first.'));
        $this->api->respond('POST', self::CODES, 200, self::ISSUED);

        $this->withCookie(BrowserHandle::COOKIE, self::HANDLE)->get('/portal')->assertHeader('Location', '/sign-in?returnTo=%2Fportal');
        $this->withCookie(BrowserHandle::COOKIE, self::HANDLE)->get('/portal/security/sign-in')->assertHeader('Location', '/sign-in?returnTo=%2Fportal%2Fsecurity%2Fsign-in');
        $this->withCookie(BrowserHandle::COOKIE, self::HANDLE)->get('/admin')->assertHeader('Location', '/sign-in?returnTo=%2Fadmin');
        $this->assertCount(1, $this->api->callsTo('POST', self::CODES), 'An honest visitor\'s pages spend one of the server\'s sign-in calls, not one each.');

        $this->withCookie(BrowserHandle::COOKIE, self::NEW_HANDLE)->get('/portal')->assertStatus(303)->assertHeader('Location', '/portal');
        $this->assertCount(2, $this->api->callsTo('POST', self::CODES), 'Another handle is asked about.');
        $this->assertSame(self::NEW_HANDLE, $this->api->callsTo('POST', self::CODES)[1]['headers']['MH-Browser-Session']);
    }

    public function test_a_form_sent_with_nobody_signed_in_here_is_never_finished_silently(): void
    {
        Route::middleware(['web', 'signedIn'])->post('/aSignedInForm', static fn (): string => 'done');

        $this->withCookie(BrowserHandle::COOKIE, self::HANDLE)->post('/aSignedInForm', [], ['Referer' => 'http://localhost/aPage'])->assertHeader('Location', '/sign-in?returnTo=%2FaPage');

        $this->assertSame([], $this->api->callsBesideTheOrganization());
    }

    public function test_signing_out_signs_the_handles_browser_out_at_the_server_and_no_silent_finish_follows(): void
    {
        $this->withSession([SessionSignInStore::GRANT => (new TokenGrant('personToken', 'renewal', time() + 600))->toArray()]);
        $this->api->respond('GET', self::CURRENT_TOKEN, 200, [
            'etag' => '"ra66878937808b105b9989496b97ae93f"',
            'person' => ['id' => 'PersonId', 'etag' => '"r0536e40c17a7be457702dcd3945910af"', 'name' => 'Sample Person'], 'signInAddress' => null, 'grantedPermissions' => [], 'clientId' => 'Frontend', 'personalTokenId' => null, 'scopes' => ['everything'],
            'issuedAt' => gmdate('Y-m-d\TH:i:s\Z', time() - 60), 'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 600), 'signInSessionId' => 'SignInSe',
            'factors' => [], 'rolePowersLive' => true, 'rolePowersUntil' => null, 'teaching' => false, 'schedulesSessions' => false, 'onFamilyAccount' => false, 'member' => false, 'photoUrl' => null,
        ]);
        $this->api->respond('DELETE', self::TOKENS_SESSION, 204);
        $this->api->respondWithHeaders('POST', self::SIGN_OUTS, 204, null, ['MH-Browser-Session' => self::NEW_HANDLE]);
        $this->api->respond('POST', self::CODES, 401, self::refusal('signInNeeded', 'Sign in first.'));

        $out = $this->withCookie(BrowserHandle::COOKIE, self::HANDLE)->post('http://forged.example/sign-out');

        $out->assertHeader('Location', '/');
        $out->assertHeader('Clear-Site-Data', '"cache"');
        $this->assertCount(1, $this->api->callsTo('DELETE', self::TOKENS_SESSION), 'The sign-in session the token belongs to is ended, whatever the handle names.');
        $this->assertSame(self::HANDLE, $this->api->callsTo('POST', self::SIGN_OUTS)[0]['headers']['MH-Browser-Session']);
        $this->assertNull(session(SessionSignInStore::GRANT));
        $this->assertSame(self::NEW_HANDLE, $this->handleCookie($out)?->getValue());
        $this->withCookie(BrowserHandle::COOKIE, self::NEW_HANDLE)->get('/portal')->assertHeader('Location', '/sign-in?returnTo=%2Fportal');
        Http::assertNothingSent();
    }

    public function test_signing_out_with_nobody_signed_in_here_still_tells_the_server(): void
    {
        $this->api->respond('POST', self::SIGN_OUTS, 204);

        $this->withCookie(BrowserHandle::COOKIE, self::HANDLE)->post('/sign-out')->assertRedirect('http://localhost');

        $this->assertCount(1, $this->api->callsTo('POST', self::SIGN_OUTS));
    }

    public function test_a_sign_out_the_server_cannot_be_told_of_forgets_the_handle_and_says_so(): void
    {
        $this->withSession([SessionSignInStore::GRANT => (new TokenGrant('personToken', 'renewal', time() + 600))->toArray()]);
        $this->api->always('GET', self::CURRENT_TOKEN, 503, self::refusal('unavailable', 'Not now.'));
        $this->api->respond('POST', self::SIGN_OUTS, 503, self::refusal('unavailable', 'Not now.'));

        $out = $this->withCookie(BrowserHandle::COOKIE, self::HANDLE)->post('http://forged.example/sign-out');

        $out->assertHeader('Location', '/sign-in');
        $out->assertHeader('Clear-Site-Data', '"cache"');
        $this->assertNull(session(SessionSignInStore::GRANT));
        $forgotten = $out->getCookie(BrowserHandle::COOKIE, false);
        $this->assertInstanceOf(Cookie::class, $forgotten);
        $this->assertTrue($forgotten->isCleared(), 'The handle is taken away, so no silent finish follows.');
        $page = $this->get('/sign-in');
        $page->assertOk()->assertSee('data-testid="signOutNotFinished"', false)->assertSee('will not be signed back in by itself');
        $page->assertSee('data-testid="signInForm"', false)->assertDontSee('https://api.mh.test', false);
        $this->get('/sign-in')->assertOk()->assertDontSee('data-testid="signOutNotFinished"', false);
    }

    public function test_a_second_sign_out_sent_before_the_first_was_answered_still_says_the_server_was_not_told(): void
    {
        $this->withSession([SessionSignInStore::GRANT => (new TokenGrant('personToken', 'renewal', time() + 600))->toArray()]);
        $this->api->always('GET', self::CURRENT_TOKEN, 503, self::refusal('unavailable', 'Not now.'));
        $this->api->respond('POST', self::SIGN_OUTS, 503, self::refusal('unavailable', 'Not now.'));
        $this->api->respond('POST', self::SIGN_OUTS, 503, self::refusal('unavailable', 'Not now.'));

        $first = $this->withCookie(BrowserHandle::COOKIE, self::HANDLE)->post('/sign-out');
        $second = $this->withCookie(BrowserHandle::COOKIE, self::HANDLE)->post('/sign-out');

        $first->assertRedirect('http://localhost/sign-in');
        $second->assertRedirect('http://localhost/sign-in');
        $this->get('/sign-in')->assertOk()->assertSee('data-testid="signOutNotFinished"', false);
        $this->assertCount(2, $this->api->callsTo('POST', self::SIGN_OUTS), 'The second press, which finds the first one\'s session gone, still asks the server and never reads as all ended.');
    }

    public function test_on_the_connectors_listener_the_form_and_the_return_address_are_https(): void
    {
        config(['frontend.frontend_origins' => 'http://localhost, https://localhost']);
        $this->app->forgetInstance(FrontendWiring::class);
        $this->fakeTokenUrl();
        $this->api->respondWithHeaders('POST', self::PASSWORDS, 200, ['state' => 'signedIn'], ['MH-Browser-Session' => self::NEW_HANDLE]);
        $this->api->respond('POST', self::CODES, 200, self::ISSUED);
        $connector = ['MH_LISTENER' => 'connector', 'REMOTE_ADDR' => 'unix:', 'HTTP_X_FORWARDED_PROTO' => 'https'];

        $page = $this->call('GET', '/sign-in', ['returnTo' => '/portal'], server: $connector);
        $this->assertSame(ContentSecurityHeaders::TRANSPORT_POLICY, $page->headers->get(ContentSecurityHeaders::TRANSPORT_HEADER), 'A browser that reached the form over HTTPS is told to keep to it.');
        $form = (string) $page->getContent();
        $this->assertStringContainsString('action="https://localhost/sign-in/password"', $form);
        $this->assertStringNotContainsString('http://localhost', $form);

        $this->call('POST', '/sign-in/password', ['address' => 'someone@example.org', 'password' => 'p'], server: $connector)->assertHeader('Location', '/portal');
        $code = $this->api->callsTo('POST', self::CODES)[0]['body'];
        $this->assertIsArray($code);
        $this->assertSame('https://localhost/sign-in/return', $code['redirectUri']);
        Http::assertSent(static fn (SentRequest $request): bool => $request['redirect_uri'] === 'https://localhost/sign-in/return');
    }

    public function test_a_renewal_the_servers_limit_holds_back_keeps_the_person_signed_in_with_the_token_they_have(): void
    {
        $this->overHttp();
        Http::fake([
            self::TOKEN_URL => Http::response(['error' => 'slow_down', 'error_description' => 'Too many calls.'], 429, ['Retry-After' => '30']),
            'https://api.mh.test/api/v1/health' => Http::response(['etag' => '"r3a9c1e5b7d2f4a6c8e0b1d3f5a7c9e2b"', 'status' => 'ok', 'checks' => []]),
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
        $this->overHttp();
        Http::fake([
            self::TOKEN_URL => Http::response(['error' => 'invalid_client', 'error_description' => 'Client authentication failed'], 401),
            'https://api.mh.test/api/v1/health' => Http::response(['etag' => '"r3a9c1e5b7d2f4a6c8e0b1d3f5a7c9e2b"', 'status' => 'ok', 'checks' => []]),
        ]);
        $this->withSession([SessionSignInStore::GRANT => (new TokenGrant('oldToken', 'oldRenewal', time() + 5))->toArray()]);
        $this->app->make('session.store')->start();

        $this->assertInstanceOf(Health::class, $this->app->make(ApiClient::class)->readHealth());

        $this->assertSame('oldRenewal', $this->app->make(SessionSignInStore::class)->grant()?->refreshToken, 'A refusal of the frontend\'s own credentials signs nobody out.');
    }

    public function test_the_frontends_own_key_refused_beside_a_good_token_keeps_the_person_signed_in_and_is_unavailable(): void
    {
        $this->overHttp();
        Http::fake([
            self::TOKEN_URL => Http::response(['error' => 'invalid_client', 'error_description' => 'Client authentication failed'], 401),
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
        $this->overHttp();
        Http::fake([
            self::TOKEN_URL => Http::response(['error' => 'slow_down', 'error_description' => 'Too many calls.'], 429, ['Retry-After' => '30']),
            'https://api.mh.test/api/v1/health' => Http::response(['etag' => '"r3a9c1e5b7d2f4a6c8e0b1d3f5a7c9e2b"', 'status' => 'ok', 'checks' => []]),
        ]);
        $this->withSession([SessionSignInStore::GRANT => (new TokenGrant('oldToken', 'oldRenewal', time() + 5))->toArray()]);
        $this->app->make('session.store')->start();
        $api = $this->app->make(ApiClient::class);

        $first = $api->readHealth();
        $second = $api->readHealth();
        $this->assertInstanceOf(Health::class, $first);
        $this->assertInstanceOf(Health::class, $second);
        $this->assertCount(1, Http::recorded(static fn (SentRequest $request): bool => $request->url() === self::TOKEN_URL), 'One request asks the token address once.');

        $this->travel(10)->seconds();
        $late = $api->readHealth();

        $this->assertInstanceOf(Refusal::class, $late);
        $this->assertSame('unavailable', $late->error->code);
        $this->assertCount(2, Http::recorded(static fn (SentRequest $request): bool => str_ends_with($request->url(), '/api/v1/health')), 'No call goes as nobody once the token has ended.');
        $this->assertSame('oldRenewal', $this->app->make(SessionSignInStore::class)->grant()?->refreshToken);
    }

    public function test_a_token_that_is_due_is_renewed_before_a_call_and_the_call_carries_the_new_one(): void
    {
        $this->overHttp();
        Http::fake([
            self::TOKEN_URL => Http::response(['token_type' => 'Bearer', 'expires_in' => 600, 'access_token' => 'newToken', 'refresh_token' => 'newRenewal']),
            'https://api.mh.test/api/v1/health' => Http::response(['etag' => '"r3a9c1e5b7d2f4a6c8e0b1d3f5a7c9e2b"', 'status' => 'ok', 'checks' => []]),
        ]);
        $this->withSession([SessionSignInStore::GRANT => (new TokenGrant('oldToken', 'oldRenewal', time() + 5))->toArray()]);
        $this->app->make('session.store')->start();

        $this->assertInstanceOf(Health::class, $this->app->make(ApiClient::class)->readHealth());

        Http::assertSent(static fn (SentRequest $request): bool => $request->url() === self::TOKEN_URL
            && $request['grant_type'] === 'refresh_token' && $request['refresh_token'] === 'oldRenewal');
        Http::assertSent(static fn (SentRequest $request): bool => str_ends_with($request->url(), '/api/v1/health')
            && $request->header('Authorization') === ['Bearer newToken']
            && $request->header('MH-Integration-Key') === [(string) getenv('MH_FRONTEND_KEY')]);
        $this->assertSame('newRenewal', $this->app->make(SessionSignInStore::class)->grant()?->refreshToken);
    }

    public function test_on_the_connectors_listener_a_page_the_front_reached_over_plain_http_is_sent_to_https_before_anything_runs(): void
    {
        Http::fake();

        $start = $this->call('GET', '/sign-in', ['returnTo' => '/portal'], server: ['MH_LISTENER' => 'connector', 'REMOTE_ADDR' => 'unix:', 'HTTP_X_FORWARDED_PROTO' => 'http']);

        $this->assertSame(308, $start->getStatusCode());
        $this->assertSame('https://localhost/sign-in?returnTo=%2Fportal', $start->headers->get('Location'));
        Http::assertNothingSent();
    }

    public function test_the_next_request_of_one_browser_reads_the_renewed_token_and_sends_the_renewal_value_once(): void
    {
        $this->overHttp();
        $this->fakeRenewalAndHealth();
        $id = $this->browserWithADueToken();

        $first = $this->asANewProcess()->withCookie('__Host-mhSession', $id)->get('/callsTheApi')->assertOk();
        $second = $this->asANewProcess()->withCookie('__Host-mhSession', $id)->get('/callsTheApi')->assertOk();

        $this->assertSame(['newToken', 'newToken'], [$first->getContent(), $second->getContent()]);
        $this->assertCount(1, Http::recorded(static fn (SentRequest $request): bool => $request->url() === self::TOKEN_URL));
    }

    public function test_a_part_s_read_of_a_signed_in_page_renews_the_token_as_any_request_and_writes_it_at_once(): void
    {
        $this->overHttp();
        $this->fakeRenewalAndHealth();
        Route::middleware(['web', 'signedIn'])->get('/aSignedInPageThatCallsTheApi', function (): string {
            $this->app->make(ApiClient::class)->readHealth();
            $sent = Http::recorded(static fn (SentRequest $request): bool => str_ends_with($request->url(), '/api/v1/health'))->last();

            return is_array($sent) ? substr((string) ($sent[0]->header('Authorization')[0] ?? ''), strlen('Bearer ')) : '';
        });
        $id = $this->browserWithADueToken();

        $read = $this->asANewProcess()->withCookie('__Host-mhSession', $id)->get('/aSignedInPageThatCallsTheApi', [StartBrowserSession::READ_AGAIN_HEADER => 'aPart'])->assertOk();
        $next = $this->asANewProcess()->withCookie('__Host-mhSession', $id)->get('/aSignedInPageThatCallsTheApi')->assertOk();

        $this->assertSame(['newToken', 'newToken'], [$read->getContent(), $next->getContent()]);
        $this->assertCount(1, Http::recorded(static fn (SentRequest $request): bool => $request->url() === self::TOKEN_URL), 'The part\'s read renewed the token and wrote it, so the next page sends the new one.');
        Http::assertNotSent(static fn (SentRequest $request): bool => $request->hasHeader('MH-Read-Again'));
    }

    public function test_a_request_waits_while_another_of_the_same_browser_holds_its_session(): void
    {
        $this->overHttp();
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

    public function test_a_person_who_comes_back_six_days_on_is_still_signed_in_and_the_page_is_drawn(): void
    {
        $this->overHttp();
        $this->fakeRenewalAndHealth();
        $id = $this->browserWithADueToken();

        $this->travel(6)->days();

        $this->asANewProcess()->withCookie('__Host-mhSession', $id)->get($this->aSignedInPage())->assertOk()->assertSee('drawn');
        $this->assertSame('newRenewal', $this->app->make(SessionSignInStore::class)->grant()?->refreshToken, 'The token was renewed with the renewal value held.');
    }

    public function test_a_person_who_comes_back_more_than_a_year_on_is_sent_to_the_sign_in_form(): void
    {
        $this->overHttp();
        $this->fakeRenewalAndHealth();
        $id = $this->browserWithADueToken();
        $this->app->instance(ApiTransport::class, $this->api);
        $this->api->respond('POST', self::CODES, 401, self::refusal('signInNeeded', 'Sign in first.'));

        $this->travel(366)->days();

        $this->asANewProcess()->withCookie('__Host-mhSession', $id)->withCookie(BrowserHandle::COOKIE, self::HANDLE)->get($this->aSignedInPage())
            ->assertHeader('Location', '/sign-in?returnTo=%2FaSignedInPage');
        $this->assertNull($this->app->make(SessionSignInStore::class)->grant());
    }

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->api = (new ScriptedApi)->always('GET', '/api/v1/organization', 200, A::organization())
            ->always('POST', self::PASSKEY_CHALLENGES, 200, A::passkeySignInChallenge());
        $this->app->instance(ApiTransport::class, $this->api);
    }

    /**
     * Send the API's calls over HTTP, faked with Laravel's HTTP fake, in place of the scripted answers.
     */
    private function overHttp(): void
    {
        $this->app->forgetInstance(ApiTransport::class);
    }

    /**
     * Answer an exchange at the token address with a token, and nothing else that is sent.
     */
    private function fakeTokenUrl(): void
    {
        Http::fake([self::TOKEN_URL => Http::response(['token_type' => 'Bearer', 'expires_in' => 600, 'access_token' => 'personToken', 'refresh_token' => 'renewalValue'])]);
    }

    /**
     * A refusal as the API answers it.
     *
     * @param  string  $code  Its code.
     * @param  string  $message  Its words for the person.
     * @return array{error: array{code: string, message: string, devMessage: string, fields: \stdClass}}
     */
    private static function refusal(string $code, string $message): array
    {
        return ['error' => ['code' => $code, 'message' => $message, 'devMessage' => 'Refused.', 'fields' => new \stdClass]];
    }

    /**
     * The cookie of the browser's handle an answer sets, decrypted.
     *
     * @param  TestResponse<Response>  $response  The answer.
     */
    private function handleCookie(TestResponse $response): ?Cookie
    {
        return $response->getCookie(BrowserHandle::COOKIE);
    }

    /**
     * Answer a renewal with a new token, once, and the health call; and give the frontend a page that
     * calls the API and shows the token it was sent with.
     */
    private function fakeRenewalAndHealth(): void
    {
        Http::fake([
            self::TOKEN_URL => Http::sequence()->push(['token_type' => 'Bearer', 'expires_in' => 600, 'access_token' => 'newToken', 'refresh_token' => 'newRenewal']),
            'https://api.mh.test/api/v1/health' => Http::response(['etag' => '"r3a9c1e5b7d2f4a6c8e0b1d3f5a7c9e2b"', 'status' => 'ok', 'checks' => []]),
        ]);
        Route::middleware('web')->get('/callsTheApi', function (): string {
            $this->app->make(ApiClient::class)->readHealth();
            $sent = Http::recorded(static fn (SentRequest $request): bool => str_ends_with($request->url(), '/api/v1/health'))->last();

            return is_array($sent) ? substr((string) ($sent[0]->header('Authorization')[0] ?? ''), strlen('Bearer ')) : '';
        });
    }

    /**
     * Give the frontend a page that only a signed-in person reaches, which calls the API and says it was
     * drawn.
     *
     * @return string The page's path.
     */
    private function aSignedInPage(): string
    {
        Route::middleware(['web', 'signedIn'])->get('/aSignedInPage', fn (): string => $this->app->make(ApiClient::class)->readHealth() instanceof Health ? 'drawn' : 'not drawn');

        return '/aSignedInPage';
    }

    /**
     * A browser signed in with a token due for renewal, its session written to the session store.
     *
     * @return string The session id its cookie names.
     */
    private function browserWithADueToken(): string
    {
        $this->withSession([SessionSignInStore::GRANT => (new TokenGrant('oldToken', 'oldRenewal', time() + 5))->toArray()]);

        return $this->sessionId($this->get('/')->assertRedirect('http://localhost/portal'));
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
