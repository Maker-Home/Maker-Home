<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use Tests\Support\Admin\ContractAnswers as A;

/**
 * The portal's form that asks to change the person's own sign-in address (App\Http\Controllers\Portal\SignInSecurity\ShowSignInAddressForm
 * and ChangeSignInAddress; docs/design.md POR-16, SEC-59, SEC-20, D200): the page begins the reauthentication,
 * one post gives it and asks the change, only the address is ever put back, and while the undo of the last
 * change can still be pressed the page says until when and offers no form.
 */
final class SignInAddressFormTest extends SignInSecurityTestCase
{
    /** The password in use typed. */
    private const string PASSWORD_IN_USE = 'thePasswordInUseNobodyKeeps';

    /** A recovery code typed. */
    private const string RECOVERY_CODE = 'k7qd-29xm-fw4t';

    public function test_the_page_begins_the_reauthentication_for_the_change_and_draws_the_form(): void
    {
        $this->signInAsMember();
        $this->scriptSecurity();
        $this->scriptReauthentication(['recoveryCode'], ['action' => 'Change the address you sign in with.']);

        $page = $this->get('/portal/security/sign-in-address');

        self::assertPortalPage($page);
        $this->assertSame(['operationId' => 'requestOwnSignInAddressChange', 'pathParameters' => ['personId' => $this->personId]], $this->api->callsTo('POST', '/api/v1/frontendReauthentications')[0]['body']);
        $page->assertSee('data-testid="signInAddressForm"', false)->assertSee('You sign in with member@example.org.');
        $page->assertSee('<h1 class="page-title">Change your email</h1>', false)->assertSee('A new email</h2>', false)->assertSee('We send a link to the new address. Your email changes once you open that link.');
        $page->assertSee('New email address')->assertSee('Current password')->assertSee('Recovery code')->assertSee('>Change email</button>', false);
        $page->assertSee('href="http://localhost/portal/security/sign-in"', false)->assertDontSee('name="from"', false);
        $page->assertDontSee('Change the address you sign in with.')->assertDontSee('data-testid="reauthentication-action"', false)->assertDontSee('data-testid="undoPending"', false);
    }

    public function test_while_the_last_change_can_be_undone_the_page_says_until_when_and_begins_no_reauthentication(): void
    {
        $this->signInAsMember();
        $this->scriptSecurity(['signInAddressChangeWaitsUntil' => '2030-01-20T12:00:00Z']);

        $page = $this->get('/portal/security/sign-in-address');

        self::assertPortalPage($page);
        $page->assertSee('data-testid="undoPending"', false)->assertSee('datetime="2030-01-20T12:00:00Z"', false);
        $page->assertSee('You changed your email a short while ago. That change can still be undone from the link we sent to your old address. You can change it again after');
        $page->assertDontSee('data-testid="signInAddressForm"', false);
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/frontendReauthentications'));
    }

    public function test_the_reauthentication_is_given_and_then_the_change_asked_in_words_that_tell_nobody_who_is_on_file(): void
    {
        $this->signInAsMember();
        $this->scriptSecurity();
        $this->api->respond('POST', '/api/v1/frontendReauthentications/'.$this->reauthenticationId.'/answers', 204);
        $this->api->respond('POST', '/api/v1/people/'.$this->personId.'/ownSignInAddressChanges', 202);

        $response = $this->post('/portal/security/sign-in-address', ['reauthenticationId' => $this->reauthenticationId, 'ways' => ['authenticatorCode', 'recoveryCode'], 'address' => 'new@example.org', 'passwordInUse' => self::PASSWORD_IN_USE, 'code' => '', 'recoveryCode' => self::RECOVERY_CODE]);

        $response->assertStatus(303)->assertRedirect('http://localhost/portal/security/sign-in');
        $this->assertSame(['way' => 'recoveryCode', 'answer' => self::RECOVERY_CODE, 'passwordInUse' => self::PASSWORD_IN_USE], $this->api->callsTo('POST', '/api/v1/frontendReauthentications/'.$this->reauthenticationId.'/answers')[0]['body']);
        $this->assertSame(['address' => 'new@example.org'], $this->api->callsTo('POST', '/api/v1/people/'.$this->personId.'/ownSignInAddressChanges')[0]['body']);
        $done = $this->get('/portal/security/sign-in');
        $done->assertSee('Link sent')->assertSee('Your email changes once you open that link.')->assertDontSee('new@example.org');
        $this->assertKeptNowhere([self::PASSWORD_IN_USE, self::RECOVERY_CODE]);
    }

    public function test_opened_from_the_profile_it_leads_back_there_and_says_the_link_was_sent_there(): void
    {
        $this->signInAsMember();
        $this->scriptSecurity();
        $this->scriptReauthentication(['recoveryCode']);
        $this->api->respond('POST', '/api/v1/frontendReauthentications/'.$this->reauthenticationId.'/answers', 204);
        $this->api->respond('POST', '/api/v1/people/'.$this->personId.'/ownSignInAddressChanges', 202);

        $page = $this->get('/portal/security/sign-in-address?from=profile');
        $response = $this->post('/portal/security/sign-in-address', ['from' => 'profile', 'reauthenticationId' => $this->reauthenticationId, 'ways' => ['recoveryCode'], 'address' => 'new@example.org', 'passwordInUse' => self::PASSWORD_IN_USE, 'recoveryCode' => self::RECOVERY_CODE]);

        $page->assertSee('href="http://localhost/portal/profile"', false)->assertSee('<input type="hidden" name="from" value="profile">', false);
        $response->assertStatus(303)->assertRedirect('http://localhost/portal/profile');
        $this->assertSame(['address' => 'new@example.org'], $this->api->callsTo('POST', '/api/v1/people/'.$this->personId.'/ownSignInAddressChanges')[0]['body']);
    }

    public function test_a_refused_change_comes_back_with_the_address_and_nothing_secret(): void
    {
        $this->signInAsMember();
        $this->scriptSecurity();
        $this->scriptReauthentication(['recoveryCode']);
        $this->api->respond('POST', '/api/v1/frontendReauthentications/'.$this->reauthenticationId.'/answers', 204);
        $this->api->respond('POST', '/api/v1/people/'.$this->personId.'/ownSignInAddressChanges', 409, A::refusal('undoPending', 'Your last change can still be undone. Try again later.'));

        $response = $this->post('/portal/security/sign-in-address', ['reauthenticationId' => $this->reauthenticationId, 'ways' => ['recoveryCode'], 'address' => 'new@example.org', 'passwordInUse' => self::PASSWORD_IN_USE, 'recoveryCode' => self::RECOVERY_CODE]);

        $response->assertStatus(303)->assertRedirect('http://localhost/portal/security/sign-in-address');
        $page = $this->get('/portal/security/sign-in-address');
        self::assertPortalPage($page);
        $page->assertSee('Your last change can still be undone. Try again later.')->assertSee('data-code="undoPending"', false)->assertSee('value="new@example.org"', false);
        $page->assertDontSee(self::PASSWORD_IN_USE)->assertDontSee(self::RECOVERY_CODE);
        $this->assertKeptNowhere([self::PASSWORD_IN_USE, self::RECOVERY_CODE]);
    }

    public function test_an_address_the_server_refuses_marks_the_address(): void
    {
        $this->signInAsMember();
        $this->scriptSecurity();
        $this->scriptReauthentication(['recoveryCode']);
        $this->api->respond('POST', '/api/v1/frontendReauthentications/'.$this->reauthenticationId.'/answers', 204);
        $this->api->respond('POST', '/api/v1/people/'.$this->personId.'/ownSignInAddressChanges', 400, A::refusal('invalidArgument', 'Give an email address.', ['address' => 'This is not an email address.']));

        $response = $this->post('/portal/security/sign-in-address', ['reauthenticationId' => $this->reauthenticationId, 'ways' => ['recoveryCode'], 'address' => 'not an address', 'passwordInUse' => self::PASSWORD_IN_USE, 'recoveryCode' => self::RECOVERY_CODE]);

        $this->assertBackWithRefusal($response, 'http://localhost/portal/security/sign-in-address', 'This is not an email address.', 'signInAddress-address');
    }

    public function test_a_wrong_answer_asks_no_change(): void
    {
        $this->signInAsMember();
        $this->scriptSecurity();
        $this->scriptReauthentication(['recoveryCode']);
        $this->api->respond('POST', '/api/v1/frontendReauthentications/'.$this->reauthenticationId.'/answers', 400, A::refusal('invalidArgument', 'That recovery code did not work.', ['answer' => 'That recovery code did not work.']));

        $response = $this->post('/portal/security/sign-in-address', ['reauthenticationId' => $this->reauthenticationId, 'ways' => ['recoveryCode'], 'address' => 'new@example.org', 'passwordInUse' => self::PASSWORD_IN_USE, 'recoveryCode' => self::RECOVERY_CODE]);

        $this->assertBackWithRefusal($response, 'http://localhost/portal/security/sign-in-address', 'That recovery code did not work.', 'signInAddress-recoveryCode');
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/people/'.$this->personId.'/ownSignInAddressChanges'));
    }

    public function test_a_link_for_the_reauthentication_comes_back_to_this_page(): void
    {
        $this->signInAsMember();
        $this->scriptReauthentication(['emailedLink']);
        $this->api->respond('POST', '/api/v1/frontendReauthentications/'.$this->reauthenticationId.'/links', 202);

        $this->post('/portal/security/sign-in-address/link', ['reauthenticationId' => $this->reauthenticationId])->assertRedirect('http://localhost/portal/security/sign-in-address');

        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/frontendReauthentications/'.$this->reauthenticationId.'/links'));
    }

    public function test_a_link_the_server_refuses_comes_back_in_its_words(): void
    {
        $this->signInAsMember();
        $this->scriptSecurity();
        $this->scriptReauthentication(['password', 'emailedLink']);
        $this->api->respond('POST', '/api/v1/frontendReauthentications/'.$this->reauthenticationId.'/links', 429, A::refusal('overLimit', 'Too many links just now.'));

        $response = $this->post('/portal/security/sign-in-address/link', ['reauthenticationId' => $this->reauthenticationId]);

        $this->assertBackWithRefusal($response, 'http://localhost/portal/security/sign-in-address', 'Too many links just now.');
    }
}
