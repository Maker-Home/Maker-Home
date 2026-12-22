<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Services\Api\BrowserHandle;
use Symfony\Component\HttpFoundation\Cookie;
use Tests\Support\Admin\ContractAnswers as A;

/**
 * The portal's form that changes the person's own password (App\Http\Controllers\Portal\SignInSecurity\ShowPasswordForm
 * and ChangePassword; docs/design.md POR-16, SEC-59, D200): the page begins the reauthentication and draws its
 * ways, and one post gives the reauthentication and then changes the password, with nothing typed kept anywhere.
 */
final class PasswordFormTest extends SignInSecurityTestCase
{
    /** The new password typed. */
    private const string NEW_PASSWORD = 'aNewPasswordNobodyKeeps';

    /** The password in use typed. */
    private const string PASSWORD_IN_USE = 'thePasswordInUseNobodyKeeps';

    /** A code from an authenticator app typed. */
    private const string CODE = '402931';

    public function test_the_page_begins_the_reauthentication_for_the_change_and_draws_its_ways(): void
    {
        $this->signInAsMember();
        $this->scriptSecurity();
        $this->scriptReauthentication();

        $page = $this->get('/portal/security/password');

        self::assertPortalPage($page);
        $begun = $this->api->callsTo('POST', '/api/v1/frontendReauthentications');
        $this->assertCount(1, $begun);
        $this->assertSame(['operationId' => 'changeOwnPassword', 'pathParameters' => ['personId' => $this->personId]], $begun[0]['body']);
        $page->assertSee('data-testid="passwordForm"', false)->assertSee('<h1 class="page-title">Change your password</h1>', false);
        $page->assertDontSee('data-testid="reauthentication-action"', false)->assertSee('href="http://localhost/portal/security/sign-in"', false);
        $page->assertSee('New password')->assertSee('At least 12 characters. We suggest 16 or more.');
        $page->assertSee('Current password')->assertSee('With a code from your authenticator app')->assertSee('With a recovery code');
        $page->assertSee('name="reauthenticationId" value="'.$this->reauthenticationId.'"', false);
        $page->assertSee('name="ways[]" value="authenticatorCode"', false)->assertSee('name="ways[]" value="recoveryCode"', false);
        $page->assertSee('>Change password</button>', false);
        $page->assertDontSee('With your passkey or security key')->assertDontSee('passkey.js')->assertDontSee('Email me a link');
        $page->assertDontSee('With your password');
    }

    public function test_a_person_with_no_second_factor_and_no_password_proves_with_a_link(): void
    {
        $this->signInAsMember();
        $this->scriptSecurity();
        $this->scriptReauthentication(['emailedLink'], ['passwordInUse' => false]);

        $page = $this->get('/portal/security/password');

        self::assertPortalPage($page);
        $page->assertSee('With a link sent to your email')->assertDontSee('With your password');
        $page->assertSee('action="http://localhost/portal/security/password/link"', false)->assertSee('Email me a link');
    }

    public function test_a_person_with_a_password_is_offered_no_link_where_the_reauthentication_asks_the_password_in_use(): void
    {
        $this->signInAsMember();
        $this->scriptSecurity();
        $this->scriptReauthentication(['password', 'emailedLink'], ['passwordInUse' => true]);

        $page = $this->get('/portal/security/password');

        self::assertPortalPage($page);
        $page->assertSee('With your password')->assertSee('Current password');
        $page->assertDontSee('With a link sent to your email')->assertDontSee('Email me a link')->assertDontSee('/portal/security/password/link');
        $this->assertSame(1, substr_count((string) $page->getContent(), 'name="passwordInUse"'), 'The password in use is asked once.');
    }

    public function test_a_passkey_of_this_address_is_one_button_and_loads_the_passkey_script(): void
    {
        $this->signInAsMember();
        $this->scriptSecurity();
        $this->scriptReauthentication(['passkeyOrSecurityKey', 'recoveryCode'], ['passkeyOptions' => ['challenge' => 'aChallenge', 'rpId' => 'localhost']]);

        $page = $this->get('/portal/security/password');

        self::assertPortalPage($page);
        $page->assertSee('data-mh-passkey="get"', false)->assertSee('data-mh-passkey-options="{&quot;challenge&quot;:&quot;aChallenge&quot;,&quot;rpId&quot;:&quot;localhost&quot;}"', false);
        $page->assertSee('name="way" value="passkeyOrSecurityKey" data-mh-passkey-button', false)->assertSee('Use your passkey');
        $page->assertSee('<script src="/assets/passkey.js?v=', false);
        $html = (string) $page->getContent();
        $this->assertLessThan(strpos($html, 'data-mh-passkey-button'), strpos($html, '>Change password</button>'), 'Enter sends the typed ways, not the passkey.');
    }

    public function test_a_passkey_made_elsewhere_is_said_beside_the_recovery_code(): void
    {
        $this->signInAsMember();
        $this->scriptSecurity();
        $this->scriptReauthentication(['recoveryCode'], ['elsewhere' => true]);

        $page = $this->get('/portal/security/password');

        $page->assertSee('data-testid="passkeyElsewhere"', false)->assertSee('Your passkey was created on another site and only works there.');
    }

    public function test_the_reauthentication_is_given_and_then_the_password_changed(): void
    {
        $this->signInAsMember();
        $this->scriptSecurity();
        $this->api->respond('POST', '/api/v1/frontendReauthentications/'.$this->reauthenticationId.'/answers', 204);
        $this->api->respond('PUT', '/api/v1/people/'.$this->personId.'/password', 204);

        $response = $this->from('/portal/security/password')->post('/portal/security/password', [
            'reauthenticationId' => $this->reauthenticationId,
            'ways' => ['authenticatorCode', 'recoveryCode'],
            'password' => self::NEW_PASSWORD,
            'passwordInUse' => self::PASSWORD_IN_USE,
            'code' => self::CODE,
            'recoveryCode' => '',
        ]);

        $response->assertStatus(303)->assertRedirect('http://localhost/portal/security/sign-in');
        $given = $this->api->callsTo('POST', '/api/v1/frontendReauthentications/'.$this->reauthenticationId.'/answers');
        $this->assertCount(1, $given);
        $this->assertSame(['way' => 'authenticatorCode', 'answer' => self::CODE, 'passwordInUse' => self::PASSWORD_IN_USE], $given[0]['body']);
        $this->assertSame(['password' => self::NEW_PASSWORD], $this->api->callsTo('PUT', '/api/v1/people/'.$this->personId.'/password')[0]['body']);
        $this->assertKeptNowhere([self::NEW_PASSWORD, self::PASSWORD_IN_USE, self::CODE]);
        $this->get('/portal/security/sign-in')->assertSee('Password changed')->assertSee('Every other browser you were signed in on is signed out.');
    }

    public function test_the_password_as_the_way_is_the_password_in_use_and_its_new_handle_is_kept(): void
    {
        $this->signInAsMember();
        $handle = 'aNewBrowserHandleOfFortyLettersAndDigit1';
        $this->api->respondWithHeaders('POST', '/api/v1/frontendReauthentications/'.$this->reauthenticationId.'/answers', 204, null, ['MH-Browser-Session' => $handle]);
        $this->api->respond('PUT', '/api/v1/people/'.$this->personId.'/password', 204);

        $response = $this->post('/portal/security/password', ['reauthenticationId' => $this->reauthenticationId, 'ways' => ['password', 'emailedLink'], 'password' => self::NEW_PASSWORD, 'passwordInUse' => self::PASSWORD_IN_USE]);

        $response->assertStatus(303);
        $this->assertSame(['way' => 'password', 'answer' => self::PASSWORD_IN_USE], $this->api->callsTo('POST', '/api/v1/frontendReauthentications/'.$this->reauthenticationId.'/answers')[0]['body']);
        $cookie = $response->getCookie(BrowserHandle::COOKIE);
        $this->assertInstanceOf(Cookie::class, $cookie);
        $this->assertSame($handle, $cookie->getValue());
    }

    public function test_a_passkeys_answer_comes_by_its_button(): void
    {
        $this->signInAsMember();
        $this->api->respond('POST', '/api/v1/frontendReauthentications/'.$this->reauthenticationId.'/answers', 204);
        $this->api->respond('PUT', '/api/v1/people/'.$this->personId.'/password', 204);
        $credential = '{"id":"aCredential","type":"public-key"}';

        $this->post('/portal/security/password', ['reauthenticationId' => $this->reauthenticationId, 'ways' => ['passkeyOrSecurityKey', 'recoveryCode'], 'way' => 'passkeyOrSecurityKey', 'answer' => $credential, 'recoveryCode' => '', 'password' => self::NEW_PASSWORD, 'passwordInUse' => self::PASSWORD_IN_USE])
            ->assertStatus(303);

        $this->assertSame(['way' => 'passkeyOrSecurityKey', 'answer' => $credential, 'passwordInUse' => self::PASSWORD_IN_USE], $this->api->callsTo('POST', '/api/v1/frontendReauthentications/'.$this->reauthenticationId.'/answers')[0]['body']);
    }

    public function test_a_wrong_answer_comes_back_to_an_empty_form_with_its_field_marked_and_nothing_changed(): void
    {
        $this->signInAsMember();
        $this->scriptSecurity();
        $this->scriptReauthentication();
        $this->api->respond('POST', '/api/v1/frontendReauthentications/'.$this->reauthenticationId.'/answers', 400, A::refusal('invalidArgument', 'That code did not work. Try the one your app shows now.', ['answer' => 'That code did not work.']));

        $response = $this->from('/portal/security/password')->post('/portal/security/password', ['reauthenticationId' => $this->reauthenticationId, 'ways' => ['authenticatorCode', 'recoveryCode'], 'password' => self::NEW_PASSWORD, 'passwordInUse' => self::PASSWORD_IN_USE, 'code' => self::CODE]);

        $this->assertBackWithRefusal($response, 'http://localhost/portal/security/password', 'That code did not work. Try the one your app shows now.', 'password-code');
        $this->assertSame([], $this->api->callsTo('PUT', '/api/v1/people/'.$this->personId.'/password'));
        $page = $this->get('/portal/security/password');
        self::assertPortalPage($page);
        foreach ([self::NEW_PASSWORD, self::PASSWORD_IN_USE, self::CODE] as $typed) {
            $page->assertDontSee($typed);
        }
        $this->assertDoesNotMatchRegularExpression('/<input[^>]*type="password"[^>]*value="[^"]+"/', (string) $page->getContent(), 'Every password field is drawn empty.');
        $this->assertKeptNowhere([self::NEW_PASSWORD, self::PASSWORD_IN_USE, self::CODE]);
    }

    public function test_a_wrong_password_in_use_marks_that_field(): void
    {
        $this->signInAsMember();
        $this->scriptSecurity();
        $this->scriptReauthentication();
        $this->api->respond('POST', '/api/v1/frontendReauthentications/'.$this->reauthenticationId.'/answers', 400, A::refusal('invalidArgument', 'That is not your password.', ['passwordInUse' => 'That is not your password.']));

        $response = $this->post('/portal/security/password', ['reauthenticationId' => $this->reauthenticationId, 'ways' => ['authenticatorCode'], 'password' => self::NEW_PASSWORD, 'passwordInUse' => 'notIt', 'code' => self::CODE]);

        $this->assertBackWithRefusal($response, 'http://localhost/portal/security/password', 'That is not your password.', 'password-passwordInUse');
    }

    public function test_a_new_password_the_server_refuses_marks_the_new_password(): void
    {
        $this->signInAsMember();
        $this->scriptSecurity();
        $this->scriptReauthentication();
        $this->api->respond('POST', '/api/v1/frontendReauthentications/'.$this->reauthenticationId.'/answers', 204);
        $this->api->respond('PUT', '/api/v1/people/'.$this->personId.'/password', 400, A::refusal('invalidArgument', 'Choose a longer password.', ['password' => 'At least 12 characters.']));

        $response = $this->post('/portal/security/password', ['reauthenticationId' => $this->reauthenticationId, 'ways' => ['authenticatorCode'], 'password' => 'short', 'passwordInUse' => self::PASSWORD_IN_USE, 'code' => self::CODE]);

        $this->assertBackWithRefusal($response, 'http://localhost/portal/security/password', 'At least 12 characters.', 'password-password');
        $this->assertKeptNowhere([self::PASSWORD_IN_USE, self::CODE]);
    }

    public function test_after_a_reauthentication_given_and_a_change_refused_the_page_asks_no_reauthentication_again_and_sends_the_change_alone(): void
    {
        $this->signInAsMember();
        $this->scriptSecurity();
        $this->scriptReauthentication(['recoveryCode']);
        $this->api->respond('POST', '/api/v1/frontendReauthentications/'.$this->reauthenticationId.'/answers', 204);
        $this->api->respond('PUT', '/api/v1/people/'.$this->personId.'/password', 400, A::refusal('invalidArgument', 'Choose a longer password.', ['password' => 'At least 12 characters.']));
        $this->api->respond('PUT', '/api/v1/people/'.$this->personId.'/password', 204);
        $this->get('/portal/security/password')->assertSee('With a recovery code');
        $this->post('/portal/security/password', ['reauthenticationId' => $this->reauthenticationId, 'ways' => ['recoveryCode'], 'password' => 'short', 'recoveryCode' => 'abcd-efgh']);
        $this->scriptSecurity();

        $page = $this->get('/portal/security/password');

        self::assertPortalPage($page);
        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/frontendReauthentications'), 'No new reauthentication is begun, so no second recovery code is spent.');
        $page->assertSee('data-testid="reauthenticated"', false)->assertSee('You confirmed it is you a moment ago')
            ->assertDontSee('name="reauthenticationId"', false)->assertDontSee('With a recovery code')->assertSee('>Change password</button>', false);

        $this->post('/portal/security/password', ['password' => self::NEW_PASSWORD])->assertRedirect('http://localhost/portal/security/sign-in');
        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/frontendReauthentications/'.$this->reauthenticationId.'/answers'), 'The change is sent alone.');
        $this->assertSame(['password' => self::NEW_PASSWORD], $this->api->callsTo('PUT', '/api/v1/people/'.$this->personId.'/password')[1]['body']);
    }

    public function test_a_form_that_answers_no_way_sends_the_change_alone(): void
    {
        $this->signInAsMember();
        $this->api->respond('PUT', '/api/v1/people/'.$this->personId.'/password', 204);

        $this->post('/portal/security/password', ['reauthenticationId' => $this->reauthenticationId, 'ways' => ['password', 'emailedLink'], 'password' => self::NEW_PASSWORD, 'passwordInUse' => ''])
            ->assertRedirect('http://localhost/portal/security/sign-in');

        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/frontendReauthentications/'.$this->reauthenticationId.'/answers'));
        $this->assertCount(1, $this->api->callsTo('PUT', '/api/v1/people/'.$this->personId.'/password'));
    }

    public function test_a_change_still_owed_its_reauthentication_says_so_in_the_servers_words(): void
    {
        $this->signInAsMember();
        $this->scriptSecurity();
        $this->scriptReauthentication(['password', 'emailedLink']);
        $this->api->respond('PUT', '/api/v1/people/'.$this->personId.'/password', 403, A::refusal('reauthenticationNeeded', 'Confirm it is you first.'));

        $response = $this->post('/portal/security/password', ['reauthenticationId' => $this->reauthenticationId, 'ways' => ['password', 'emailedLink'], 'password' => self::NEW_PASSWORD]);

        $this->assertBackWithRefusal($response, 'http://localhost/portal/security/password', 'Confirm it is you first.');
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/tokens/current/requestReauthentication'), 'Never round the server\'s pages.');
    }

    public function test_a_link_is_emailed_for_the_reauthentication_and_the_page_says_what_to_do_next(): void
    {
        $this->signInAsMember();
        $this->scriptSecurity();
        $this->scriptReauthentication(['password', 'emailedLink']);
        $this->scriptReauthentication(['password', 'emailedLink']);
        $this->api->respond('POST', '/api/v1/frontendReauthentications/'.$this->reauthenticationId.'/links', 202);

        $this->post('/portal/security/password/link', ['reauthenticationId' => $this->reauthenticationId])->assertRedirect('http://localhost/portal/security/password');

        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/frontendReauthentications/'.$this->reauthenticationId.'/links'));
        $this->get('/portal/security/password')->assertSee('Link sent')->assertSee('Open it in this browser and press Confirm.');
    }

    public function test_a_reauthentication_the_server_will_not_begin_is_the_refusal_page(): void
    {
        $this->signInAsMember();
        $this->scriptSecurity();
        $this->api->respond('POST', '/api/v1/frontendReauthentications', 429, A::refusal('overLimit', 'Too many tries just now. Wait a minute.'));

        self::assertPortalPage($this->get('/portal/security/password')->assertSee('Too many requests. Wait 60 seconds and reload.'), 429);
    }

    public function test_a_failure_while_the_form_is_sent_is_the_plain_error_page_without_what_was_typed(): void
    {
        config(['app.debug' => true]);
        $this->signInAsMember();
        $this->api->respondOutsideTheContract('POST', '/api/v1/frontendReauthentications/'.$this->reauthenticationId.'/answers', 400, ['notARefusal' => true]);

        $response = $this->post('/portal/security/password', ['reauthenticationId' => $this->reauthenticationId, 'ways' => ['authenticatorCode'], 'password' => self::NEW_PASSWORD, 'passwordInUse' => self::PASSWORD_IN_USE, 'code' => self::CODE]);

        $response->assertStatus(500);
        foreach ([self::NEW_PASSWORD, self::PASSWORD_IN_USE, self::CODE] as $typed) {
            $response->assertDontSee($typed);
        }
        $this->assertKeptNowhere([self::NEW_PASSWORD, self::PASSWORD_IN_USE, self::CODE]);
    }

    public function test_nobody_signed_in_is_sent_to_sign_in(): void
    {
        $this->get('/portal/security/password')->assertRedirect();
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/frontendReauthentications'));
    }
}
