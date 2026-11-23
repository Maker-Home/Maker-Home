<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use Tests\Support\Admin\ContractAnswers as A;

/**
 * The portal's page of how a person signs in (App\Http\Controllers\Portal\SignInSecurity\ShowSignInSecurity;
 * docs/design.md POR-16, D199): the address and whether they have a password, as the server answers them,
 * and the ways to the pages that change the password, the address and the second factors.
 */
final class SignInSecurityTest extends SignInSecurityTestCase
{
    public function test_the_page_says_how_the_person_signs_in_and_leads_to_each_change(): void
    {
        $this->signInAsMember();
        $this->scriptSecurity();

        $page = $this->get('/portal/security/signIn');

        self::assertPortalPage($page);
        $page->assertSee('data-testid="signInSecurity"', false)->assertSee('member@example.org')->assertSee('You have a password.');
        $page->assertSee('href="http://localhost/portal/security/password"', false)->assertSee('Change your password');
        $page->assertSee('href="http://localhost/portal/security/signInAddress"', false)->assertSee('>Change your email</a>', false);
        $page->assertSee('<div class="fw-bold">Email</div>', false)->assertDontSee('Sign-in email')->assertSee('href="http://localhost/portal/security/secondFactors"', false);
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/frontendReauthentications'), 'Reading asks no reauthentication.');
    }

    public function test_a_person_whose_password_signs_nobody_in_is_offered_to_set_one(): void
    {
        $this->signInAsMember();
        $this->scriptSecurity(['hasPassword' => false, 'signInAddress' => null]);

        $page = $this->get('/portal/security/signIn');

        $page->assertSee('You have no password. You can set one.')->assertSee('Set a password')->assertSee('None');
    }

    public function test_a_read_the_server_refuses_is_the_refusal_page_in_its_words(): void
    {
        $this->signInAsMember();
        $this->api->answer('GET', '/api/v1/people/'.$this->personId.'/signInSecurity', 404, A::refusal('notFound', 'There is no such person.'));

        self::assertPortalPage($this->get('/portal/security/signIn')->assertSee('There is no such person.'), 404);
    }

    public function test_a_page_read_by_a_browser_the_server_no_longer_knows_offers_to_sign_in_again_and_comes_back_to_it(): void
    {
        $this->signInAsMember();
        $this->api->answer('GET', '/api/v1/people/'.$this->personId.'/signInSecurity', 401, A::refusal('signInNeeded', 'Please sign in again.'));
        $this->api->answer('POST', '/api/v1/frontendSignIns/signOuts', 204);
        $this->api->answer('DELETE', '/api/v1/people/'.$this->personId.'/signInSessions/'.$this->sessionId, 204);

        $page = $this->get('/portal/security/signIn');

        $page->assertSee('Please sign in again.')->assertSee('data-testid="signInAgainWay"', false)->assertSee('>Sign in again</button>', false);
        $page->assertSee('<form method="post" action="/signOut" data-mh-sign-out>', false)->assertSee('name="returnTo" value="/portal/security/signIn"', false);

        $this->post('/signOut', ['returnTo' => '/portal/security/signIn'])->assertRedirect('/signIn?returnTo=%2Fportal%2Fsecurity%2FsignIn');
        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/frontendSignIns/signOuts'), 'The frontend\'s sign-in is ended at the server.');
        $this->get('/signIn')->assertOk();
    }

    public function test_signing_out_to_sign_in_again_never_goes_off_the_frontend(): void
    {
        $this->signInAsMember();
        $this->api->answer('POST', '/api/v1/frontendSignIns/signOuts', 204);
        $this->api->answer('DELETE', '/api/v1/people/'.$this->personId.'/signInSessions/'.$this->sessionId, 204);

        $this->post('/signOut', ['returnTo' => '//elsewhere.example.org/'])->assertRedirect(route('public.home'));
    }
}
