<?php

declare(strict_types=1);

namespace Tests\Feature\SignIn\SecondFactor;

use App\ApiClient\ApiTransport;
use App\Services\Api\BrowserHandle;
use Symfony\Component\HttpFoundation\Cookie;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\ScriptedApi;
use Tests\TestCase;

/**
 * The frontend's page for the step after the first factor (App\Http\Controllers\SignIn\SecondFactor,
 * docs/design.md SEC-2, SEC-59, SEC-61, D199): the ways the step offers drawn in its order, the
 * sentence for passkeys made at another address, the answer passed on as typed under the browser's
 * handle, and the browser sent on only on the state the answer gives.
 */
final class SecondFactorStepTest extends TestCase
{
    /** The operation that begins the step. */
    private const string BEGIN = '/api/v1/frontendSignIns/secondFactorSteps';

    /** The operation that answers it. */
    private const string ANSWER = '/api/v1/frontendSignIns/secondFactorAnswers';

    /** The handle the browser's cookie holds. */
    private const string HANDLE = 'aBrowserHandleOfFortyLettersAndDigits123';

    /** The handle a sign-in gives. */
    private const string SIGNED_IN_HANDLE = 'theSignedInBrowserHandleOfFortyLetters12';

    /** The challenge a passkey's options carry. */
    private const string CHALLENGE = 'aPasskeyChallengeInBase64Url';

    private ScriptedApi $api;

    public function test_the_page_begins_the_step_under_the_handle_and_draws_the_passkey_first_then_the_code_and_the_two_links(): void
    {
        $this->api->respond('POST', self::BEGIN, 200, self::step(['authenticatorCode', 'passkeyOrSecurityKey', 'recoveryCode'], true));

        $page = $this->withCookie(BrowserHandle::COOKIE, self::HANDLE)->get('/sign-in/second-factor?step=signIn');

        $page->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $page->assertSee('data-testid="secondFactorStep"', false)->assertSee('<title>Verify it&#039;s you', false);
        $page->assertSeeInOrder(['Finish signing in with your second factor.', 'Use your passkey', 'or', 'Code from your authenticator app', 'Continue', 'Use a recovery code', 'Lost your second factor?']);
        $page->assertSee('inputmode="numeric" autocomplete="one-time-code" autofocus', false);
        $page->assertSee('data-mh-passkey="get"', false)->assertSee(self::CHALLENGE)->assertSee('/assets/passkey.js?v=', false);
        $page->assertSee('name="way" value="authenticatorCode"', false)->assertSee('name="way" value="passkeyOrSecurityKey"', false);
        $page->assertDontSee('name="way" value="recoveryCode"', false)->assertDontSee('Start again');
        $page->assertSee('href="/sign-in/second-factor?step=signIn&amp;way=recoveryCode" data-mh-target="secondFactorCard secondFactorLost"', false);
        $page->assertSee('href="/sign-in/second-factor?step=signIn&amp;lost=1" data-mh-target="secondFactorCard secondFactorLost"', false);
        $page->assertSee('id="secondFactorCard" data-mh-part', false)->assertSee('id="secondFactorLost" data-mh-part', false);
        $page->assertDontSee('data-testid="passkeyElsewhere"', false)->assertDontSee('data-testid="passkeysNotHere"', false);
        $call = $this->api->callsTo('POST', self::BEGIN)[0];
        $this->assertSame(['step' => 'signIn'], $call['body']);
        $this->assertSame(self::HANDLE, $call['headers']['MH-Browser-Session'] ?? null);
    }

    public function test_a_way_the_step_does_not_offer_has_no_form(): void
    {
        $this->api->respond('POST', self::BEGIN, 200, self::step(['authenticatorCode'], false));

        $page = $this->get('/sign-in/second-factor?step=link');

        $page->assertOk()->assertSee('Code from your authenticator app')->assertSee('Before this link continues, verify with your second factor.');
        $page->assertDontSee('Use a recovery code')->assertDontSee('data-mh-passkey', false)->assertDontSee('passkey.js');
        $page->assertSee('name="step" value="link"', false);
        $this->assertSame(['step' => 'link'], $this->api->callsTo('POST', self::BEGIN)[0]['body']);
    }

    public function test_passkeys_made_at_another_address_are_told_where_the_passkey_would_be(): void
    {
        $this->api->respond('POST', self::BEGIN, 200, self::step(['authenticatorCode', 'recoveryCode'], false, elsewhere: true));

        $page = $this->get('/sign-in/second-factor?step=signIn');

        $page->assertOk()->assertSeeInOrder(['data-testid="passkeyElsewhere"', 'Code from your authenticator app', 'Use a recovery code'], false);
        $page->assertSee('created on the sign-in pages at another address');
        $page->assertDontSee('data-mh-passkey', false);
    }

    public function test_passkeys_elsewhere_with_no_recovery_code_offered_are_still_told(): void
    {
        $this->api->respond('POST', self::BEGIN, 200, self::step(['authenticatorCode'], false, elsewhere: true));

        $this->get('/sign-in/second-factor?step=signIn')->assertOk()->assertSee('data-testid="passkeyElsewhere"', false);
    }

    public function test_on_a_number_address_the_passkey_says_a_browser_refuses_it_there(): void
    {
        $this->api->respond('POST', self::BEGIN, 200, self::step(['passkeyOrSecurityKey', 'recoveryCode'], true));

        $page = $this->get('http://127.0.0.1/sign-in/second-factor?step=signIn');

        $page->assertOk()->assertSee('data-testid="passkeysNotHere"', false)->assertDontSee('data-mh-passkey="get"', false);
        $page->assertSee('Use a recovery code');
    }

    public function test_use_a_recovery_code_draws_the_recovery_codes_form_in_place_of_the_codes_with_its_two_links(): void
    {
        $this->api->respond('POST', self::BEGIN, 200, self::step(['passkeyOrSecurityKey', 'authenticatorCode', 'recoveryCode'], true));

        $page = $this->get('/sign-in/second-factor?step=signIn&way=recoveryCode', ['MH-Target' => 'secondFactorCard secondFactorLost']);

        $page->assertOk()->assertSeeInOrder(['id="secondFactorCard" data-mh-part', 'Use one of the recovery codes you were given when you set up your second factor. Each works once.', 'Recovery code', 'Continue', 'Back to the code', 'Lost your second factor?', 'id="secondFactorLost" data-mh-part'], false);
        $page->assertSee('name="way" value="recoveryCode"', false)->assertDontSee('name="way" value="authenticatorCode"', false)->assertDontSee('data-mh-passkey="get"', false);
        $page->assertSee('href="/sign-in/second-factor?step=signIn" data-mh-target="secondFactorCard secondFactorLost" data-testid="backToCode"', false);
        $page->assertSee('href="/sign-in/second-factor?step=signIn&amp;way=recoveryCode&amp;lost=1" data-mh-target="secondFactorCard secondFactorLost"', false);
        $page->assertSee('/assets/passkey.js?v=', false);
        $page->assertDontSee('Start again');
    }

    public function test_back_to_the_code_draws_the_code_again_with_the_new_challenge(): void
    {
        $this->api->respond('POST', self::BEGIN, 200, self::step(['passkeyOrSecurityKey', 'authenticatorCode', 'recoveryCode'], true));

        $page = $this->get('/sign-in/second-factor?step=signIn', ['MH-Target' => 'secondFactorCard secondFactorLost']);

        $page->assertOk()->assertSeeInOrder(['id="secondFactorCard" data-mh-part', 'data-mh-passkey="get"', self::CHALLENGE, 'Code from your authenticator app', 'Use a recovery code'], false);
        $this->assertCount(1, $this->api->callsTo('POST', self::BEGIN), 'The page drawn again begins the step again, so the passkey\'s challenge is new.');
    }

    public function test_lost_your_second_factor_opens_the_card_under_the_card_with_start_again(): void
    {
        foreach (['/sign-in/second-factor?step=signIn&lost=1' => 'Code from your authenticator app', '/sign-in/second-factor?step=signIn&way=recoveryCode&lost=1' => 'Back to the code'] as $address => $stillShown) {
            $this->api->respond('POST', self::BEGIN, 200, self::step(['authenticatorCode', 'recoveryCode'], false));

            $page = $this->get($address, ['MH-Target' => 'secondFactorCard secondFactorLost']);

            $page->assertOk()->assertSeeInOrder(['id="secondFactorCard" data-mh-part', $stillShown, 'id="secondFactorLost" data-mh-part', 'data-mh-reveal', 'Lost your second factor?', 'Use one of your recovery codes if you have them. If you have none, ask an admin of the organization to reset your second factor.', 'Start again'], false);
            $page->assertSee('href="/sign-in"', false);
        }
    }

    public function test_the_lost_factors_card_is_hidden_until_its_link_is_pressed(): void
    {
        $this->api->respond('POST', self::BEGIN, 200, self::step(['authenticatorCode', 'recoveryCode'], false));

        $page = $this->get('/sign-in/second-factor?step=signIn');

        $page->assertOk()->assertSee('id="secondFactorLost" data-mh-part data-testid="secondFactorLost">', false);
        $page->assertDontSee('data-testid="lostFactor"', false)->assertDontSee('ask an admin of the organization to reset your second factor');
    }

    public function test_a_person_with_a_passkey_and_no_app_sees_the_passkey_and_the_two_links_alone(): void
    {
        $this->api->respond('POST', self::BEGIN, 200, self::step(['passkeyOrSecurityKey', 'recoveryCode'], true));

        $page = $this->get('/sign-in/second-factor?step=signIn');

        $page->assertOk()->assertSeeInOrder(['Use your passkey', 'Use a recovery code', 'Lost your second factor?']);
        $page->assertDontSee('Code from your authenticator app')->assertDontSee('hr-text', false);
    }

    public function test_a_person_whose_only_way_here_is_a_recovery_code_is_shown_its_form_first(): void
    {
        $this->api->respond('POST', self::BEGIN, 200, self::step(['recoveryCode'], false, elsewhere: true));

        $page = $this->get('/sign-in/second-factor?step=signIn');

        $page->assertOk()->assertSeeInOrder(['data-testid="passkeyElsewhere"', 'Use one of the recovery codes you were given', 'name="way" value="recoveryCode"', 'Lost your second factor?'], false);
        $page->assertDontSee('Back to the code');
    }

    public function test_a_wrong_recovery_code_draws_its_form_open_again(): void
    {
        $this->api->respond('POST', self::ANSWER, 400, A::refusal('invalidArgument', 'Check the fields marked.', ['answer' => 'That recovery code is not right, or was used already.']));
        $this->api->respond('POST', self::BEGIN, 200, self::step(['authenticatorCode', 'recoveryCode'], false));

        $page = $this->post('/sign-in/second-factor', ['step' => 'signIn', 'way' => 'recoveryCode', 'answer' => 'abcd-efgh']);

        $page->assertStatus(422)->assertSeeInOrder(['That recovery code is not right, or was used already.', 'name="way" value="recoveryCode"', 'Back to the code'], false);
        $page->assertDontSee('value="abcd-efgh"', false)->assertDontSee('name="way" value="authenticatorCode"', false);
    }

    public function test_a_step_that_needs_no_second_factor_goes_on_to_the_new_password(): void
    {
        $this->api->respond('POST', self::BEGIN, 200, ['state' => 'newPasswordNeeded', 'ways' => [], 'passkeyOptions' => null, 'elsewhere' => false]);

        $this->get('/sign-in/second-factor?step=link')->assertStatus(303)->assertRedirect('/sign-in/new-password');
    }

    public function test_a_sign_in_that_ran_out_says_so_and_leads_to_start_again(): void
    {
        $this->api->respond('POST', self::BEGIN, 409, A::refusal('signInRanOut', 'This sign-in waited too long. Start again.'));

        $page = $this->get('/sign-in/second-factor?step=signIn');

        $page->assertStatus(409)->assertSee('data-testid="secondFactorStopped"', false)->assertSee('This sign-in waited too long. Start again.');
        $page->assertSee('href="/sign-in"', false)->assertDontSee('Try again')->assertDontSee('name="answer"', false);
        $page->assertDontSee('A developer\'s message the page never shows.');
    }

    public function test_a_key_that_may_not_sign_people_in_is_the_sign_in_forms_own_page_whether_drawn_or_answered(): void
    {
        $this->api->respond('POST', self::BEGIN, 403, A::refusal('permissionMissing', 'This site may not do that.', [], 'system.signIn.pass'));
        $this->api->respond('POST', self::ANSWER, 403, A::refusal('permissionMissing', 'This site may not do that.', [], 'system.signIn.pass'));

        $drawn = $this->get('/sign-in/second-factor?step=signIn');
        $answered = $this->post('/sign-in/second-factor', ['step' => 'signIn', 'way' => 'authenticatorCode', 'answer' => '123456']);

        foreach ([$drawn, $answered] as $page) {
            $page->assertStatus(503)->assertSee('data-testid="signInRefused"', false)->assertSee('data-testid="keyMayNotSignIn"', false);
            $page->assertDontSee('data-testid="secondFactorStopped"', false)->assertDontSee('This site may not do that.');
            $this->assertStringContainsString('no-store', (string) $page->headers->get('Cache-Control'));
        }
        $this->assertCount(1, $this->api->callsTo('POST', self::BEGIN), 'An answer refused so draws no step again.');
    }

    public function test_a_wait_before_the_step_is_drawn_can_be_tried_again(): void
    {
        $this->api->respond('POST', self::BEGIN, 429, A::refusal('overLimit', 'Too many tries. Please wait a moment and try again.'));

        $page = $this->get('/sign-in/second-factor?step=link');

        $page->assertStatus(429)->assertSee('Too many tries. Please wait a moment and try again.');
        $page->assertSee('href="/sign-in/second-factor?step=link"', false)->assertSee('Start again');
    }

    public function test_a_step_that_is_not_one_is_not_found_and_calls_nothing(): void
    {
        $this->get('/sign-in/second-factor')->assertNotFound();
        $this->get('/sign-in/second-factor?step=reset')->assertNotFound();
        $this->post('/sign-in/second-factor', ['step' => 'other', 'way' => 'recoveryCode', 'answer' => '1'])->assertNotFound();

        $this->assertSame([], $this->api->callsBesideTheOrganization());
    }

    public function test_a_right_code_signs_in_keeps_the_new_handle_and_goes_on_to_finish(): void
    {
        $this->api->respondWithHeaders('POST', self::ANSWER, 200, ['state' => 'signedIn'], ['MH-Browser-Session' => self::SIGNED_IN_HANDLE]);

        $response = $this->withCookie(BrowserHandle::COOKIE, self::HANDLE)
            ->post('/sign-in/second-factor', ['step' => 'signIn', 'way' => 'authenticatorCode', 'answer' => '123456']);

        $response->assertStatus(303)->assertRedirect('/sign-in/finish');
        $call = $this->api->callsTo('POST', self::ANSWER)[0];
        $this->assertSame(['step' => 'signIn', 'way' => 'authenticatorCode', 'answer' => '123456'], $call['body']);
        $this->assertSame(self::HANDLE, $call['headers']['MH-Browser-Session'] ?? null);
        $cookie = $response->getCookie(BrowserHandle::COOKIE);
        $this->assertInstanceOf(Cookie::class, $cookie);
        $this->assertSame(self::SIGNED_IN_HANDLE, $cookie->getValue());
        $this->assertSame([], $this->api->callsTo('POST', self::BEGIN));
    }

    public function test_a_right_answer_at_a_links_step_goes_on_to_the_new_password(): void
    {
        $this->api->respond('POST', self::ANSWER, 200, ['state' => 'newPasswordNeeded']);

        $this->post('/sign-in/second-factor', ['step' => 'link', 'way' => 'recoveryCode', 'answer' => 'abcd-efgh-ijkl'])
            ->assertStatus(303)->assertRedirect('/sign-in/new-password');

        $this->assertSame(['step' => 'link', 'way' => 'recoveryCode', 'answer' => 'abcd-efgh-ijkl'], $this->api->callsTo('POST', self::ANSWER)[0]['body']);
    }

    public function test_a_passkeys_answer_is_passed_on_as_the_browser_gave_it(): void
    {
        $passkeyAnswer = '{"id":"aCredential","type":"public-key","response":{"signature":"aSignature"}}';
        $this->api->respond('POST', self::ANSWER, 200, ['state' => 'signedIn']);

        $this->post('/sign-in/second-factor', ['step' => 'signIn', 'way' => 'passkeyOrSecurityKey', 'answer' => $passkeyAnswer])->assertRedirect('/sign-in/finish');

        $this->assertSame(['step' => 'signIn', 'way' => 'passkeyOrSecurityKey', 'answer' => $passkeyAnswer], $this->api->callsTo('POST', self::ANSWER)[0]['body']);
    }

    public function test_an_answer_that_leaves_the_step_waiting_sends_nobody_on(): void
    {
        $this->api->respond('POST', self::ANSWER, 200, ['state' => 'secondFactorNeeded']);
        $this->api->respond('POST', self::BEGIN, 200, self::step(['authenticatorCode'], false));

        $this->post('/sign-in/second-factor', ['step' => 'signIn', 'way' => 'authenticatorCode', 'answer' => '123456'])
            ->assertOk()->assertSee('data-testid="secondFactorStep"', false);
    }

    public function test_a_wrong_code_draws_the_step_again_empty_in_the_servers_words_with_a_new_challenge(): void
    {
        $this->api->respond('POST', self::ANSWER, 400, A::refusal('invalidArgument', 'Check the fields marked.', ['answer' => 'That code is not right. Try again.']));
        $this->api->respond('POST', self::BEGIN, 200, self::step(['passkeyOrSecurityKey', 'authenticatorCode'], true));

        $page = $this->post('/sign-in/second-factor', ['step' => 'signIn', 'way' => 'authenticatorCode', 'answer' => '654321']);

        $page->assertStatus(422)->assertSee('data-testid="secondFactorError"', false)->assertSee('That code is not right. Try again.');
        $page->assertSee('data-code="invalidArgument"', false)->assertSee(self::CHALLENGE);
        $page->assertDontSee('value="654321"', false)->assertDontSee('>654321<', false)->assertDontSee('A developer\'s message the page never shows.');
        $this->assertCount(1, $this->api->callsTo('POST', self::BEGIN));
    }

    public function test_too_many_wrong_answers_say_to_wait_in_the_servers_words(): void
    {
        $this->api->respond('POST', self::ANSWER, 429, A::refusal('overLimit', 'Too many failed attempts. Wait a few minutes, then try again.'));
        $this->api->respond('POST', self::BEGIN, 200, self::step(['authenticatorCode'], false));

        $page = $this->post('/sign-in/second-factor', ['step' => 'signIn', 'way' => 'authenticatorCode', 'answer' => '111111']);

        $page->assertStatus(429)->assertSee('Too many failed attempts. Wait a few minutes, then try again.')->assertDontSee('value="111111"', false)->assertDontSee('>111111<', false);
    }

    public function test_an_answer_to_a_sign_in_that_ran_out_leads_to_start_again(): void
    {
        $this->api->respond('POST', self::ANSWER, 409, A::refusal('signInRanOut', 'This sign-in waited too long. Start again.'));

        $page = $this->post('/sign-in/second-factor', ['step' => 'signIn', 'way' => 'recoveryCode', 'answer' => 'abcd-efgh-ijkl']);

        $page->assertStatus(409)->assertSee('This sign-in waited too long. Start again.')->assertSee('href="/sign-in"', false);
        $this->assertSame([], $this->api->callsTo('POST', self::BEGIN));
    }

    public function test_a_way_that_is_not_one_is_not_sent_and_the_step_is_drawn_again(): void
    {
        $this->api->respond('POST', self::BEGIN, 200, self::step(['authenticatorCode'], false));

        $this->post('/sign-in/second-factor', ['step' => 'signIn', 'way' => 'aWayNobodyOffers', 'answer' => '123456'])
            ->assertOk()->assertSee('data-testid="secondFactorStep"', false);

        $this->assertSame([], $this->api->callsTo('POST', self::ANSWER));
    }

    /**
     * A step's answer, as `beginSecondFactorStep` gives it while the step waits.
     *
     * @param  list<string>  $ways  The ways offered, in order.
     * @param  bool  $passkey  Whether a passkey's options are given.
     * @param  bool  $elsewhere  Whether the person's passkeys all belong to another address.
     * @return array<string, mixed>
     */
    private static function step(array $ways, bool $passkey, bool $elsewhere = false): array
    {
        return [
            'state' => 'secondFactorNeeded',
            'ways' => $ways,
            'passkeyOptions' => $passkey ? ['challenge' => self::CHALLENGE, 'rpId' => 'localhost', 'allowCredentials' => [], 'userVerification' => 'preferred'] : null,
            'elsewhere' => $elsewhere,
        ];
    }

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->api = (new ScriptedApi)->always('GET', '/api/v1/organization', 200, A::organization());
        $this->app->instance(ApiTransport::class, $this->api);
        $this->withCookie(BrowserHandle::COOKIE, self::HANDLE);
    }
}
