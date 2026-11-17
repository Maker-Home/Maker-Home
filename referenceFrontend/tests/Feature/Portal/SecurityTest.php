<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Services\Admin\Reauthentications;
use App\Services\SignIn\SessionSignInStore;
use App\Support\SignIn\TokenGrant;
use Illuminate\Contracts\Session\Session;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Admin\ContractAnswers as A;

/**
 * The portal's security page (App\Http\Controllers\Portal\Security): where the person is signed in,
 * ending one session or all, personal tokens made through the dialog that confirms it is you and
 * revoked, and the way to the portal's sign-in security pages (docs/design.md POR-16, SEC-21, API-18).
 */
final class SecurityTest extends PortalTestCase
{
    /** A browser's own identification string, as the API answers a sign-in's device. */
    private const string FIREFOX = 'Mozilla/5.0 (X11; Linux x86_64; rv:128.0) Gecko/20100101 Firefox/128.0';

    public function test_the_page_lists_where_one_is_signed_in_by_a_short_name_and_the_tokens_under_them(): void
    {
        $this->signInAsMember();
        $this->scriptLists();

        $response = $this->get('/portal/security');

        self::assertPortalPage($response);
        $html = (string) $response->getContent();
        $response->assertSee('<title>Where you are signed in · ', false)->assertSee('<h1 class="page-title">Where you are signed in</h1>', false);
        $response->assertSeeInOrder(['data-testid="signInSessions"', 'This browser', 'Phone, Sample browser', 'Sign out here', 'Firefox on Linux', '>Sign out<'], false);
        $response->assertDontSee(self::FIREFOX)->assertSee('<span class="visually-hidden"> on Firefox on Linux</span>', false);
        $response->assertSeeInOrder(['data-testid="signInSessions"', 'data-testid="personalTokens"', 'Personal access tokens, for your own scripts', 'Calendar script', 'data-testid="makeTokenForm"'], false);
        $response->assertSee('A personal access token lets your own scripts act as you.')->assertSee('You may be asked to confirm it is you. The token is shown once, on the next page.');
        $response->assertSee('data-label="Last used"', false)->assertSee('data-actions', false);
        $response->assertDontSee('returnTo=%2Fportal%2Fsecurity', false)->assertDontSee('Change how you sign in');
        $this->assertMatchesRegularExpression('#<form method="post" action="http://localhost/portal/security/sessions/'.$this->sessionId.'"\s+data-mh-sign-out(="")?\s*>#', $html);
        $this->assertDoesNotMatchRegularExpression('#<form method="post" action="http://localhost/portal/security/sessions/'.A::id('otherDevice').'"\s+data-mh-sign-out#', $html, 'Ending another browser\'s sign-in does not sign this one out.');
    }

    public function test_signing_out_everywhere_is_an_are_you_sure_box_that_signs_this_browser_out(): void
    {
        $this->signInAsMember();
        $this->scriptLists();

        $html = (string) $this->get('/portal/security')->getContent();

        $this->assertSame(1, preg_match('#<details class="mh-confirm-action" id="endAll".*?</details>#s', $html, $found), 'The box is on the page.');
        $box = $found[0] ?? '';
        $this->assertStringContainsString('<summary class="btn btn-outline-danger">Sign out everywhere</summary>', $box);
        $this->assertStringContainsString('<h2 class="mh-modal__title" id="endAllTitle">Sign out everywhere?</h2>', $box);
        $this->assertMatchesRegularExpression('#<form class="mh-modal__form" method="post" action="http://localhost/portal/security/sessions"\s*data-mh-sign-out\s*>#', $box);
        $this->assertStringContainsString('name="_method" value="DELETE"', $box);
        $this->assertStringContainsString('You are signed out on every browser and device, this one included.', $box);
        $this->assertStringContainsString('data-mh-modal-close>Stay signed in</a>', $box);
        $this->assertStringContainsString('<button type="submit" class="btn btn-danger">Sign out everywhere</button>', $box);
        $this->assertStringNotContainsString('data-bs-toggle', $html, 'Nothing needs the kit\'s own script to open.');
    }

    public function test_the_page_and_how_you_sign_in_share_a_strip_of_tabs_that_leads_each_to_the_other(): void
    {
        $this->signInAsMember();
        $this->scriptLists();
        $this->api->answer('GET', '/api/v1/people/'.$this->personId.'/signInSecurity', 200, [
            'signInAddress' => 'member@example.org',
            'hasPassword' => true,
            'minPasswordLength' => 12,
            'suggestedPasswordLength' => 16,
            'signInAddressChangeWaitsUntil' => null,
        ]);

        $sessions = self::tabsOf($this->get('/portal/security'));
        $signIn = self::tabsOf($this->get('/portal/security/signIn'));

        $tab = static fn (string $href, string $label, bool $shown): string => '#<a href="'.preg_quote($href, '#').'"\s*'.($shown ? 'aria-current="page"\s*' : '').'>'.$label.'</a>#';
        $this->assertMatchesRegularExpression($tab('http://localhost/portal/security/signIn', 'How you sign in', false), $sessions);
        $this->assertMatchesRegularExpression($tab('http://localhost/portal/security', 'Where you are signed in', true), $sessions);
        $this->assertMatchesRegularExpression($tab('http://localhost/portal/security#tokensTitle', 'Personal access tokens', false), $sessions);
        $this->assertMatchesRegularExpression($tab('http://localhost/portal/security/signIn', 'How you sign in', true), $signIn);
        $this->assertMatchesRegularExpression($tab('http://localhost/portal/security', 'Where you are signed in', false), $signIn);
        $this->assertSame(1, substr_count($sessions, 'aria-current'), 'The page marks one tab.');
        $this->assertSame(1, substr_count($signIn, 'aria-current'), 'The page marks one tab.');
        $this->assertStringContainsString('<h2 class="card-title" id="tokensTitle">', (string) $this->get('/portal/security')->getContent(), 'The tokens\' tab leads to a part the page holds.');
    }

    public function test_a_list_the_api_refuses_is_the_refusal_page_in_its_words(): void
    {
        $this->signInAsMember();
        $this->api->answer('GET', '/api/v1/people/'.$this->personId.'/signInSessions', 429, A::refusal('overLimit', 'Too many requests just now.'));

        self::assertPortalPage($this->get('/portal/security')->assertSee('Too many requests just now.'), 429);
    }

    public function test_ending_another_session_says_so(): void
    {
        $this->signInAsMember();
        $this->scriptLists();
        $other = A::id('otherDevice');
        $this->api->answer('DELETE', '/api/v1/people/'.$this->personId.'/signInSessions/'.$other, 204);

        $this->delete('/portal/security/sessions/'.$other)->assertRedirect('http://localhost/portal/security');

        $this->assertCount(1, $this->api->callsTo('DELETE', '/api/v1/people/'.$this->personId.'/signInSessions/'.$other));
        $this->get('/portal/security')->assertSee('That device is signed out.')->assertDontSee('The session was ended.');
        $this->assertNotNull(session(SessionSignInStore::GRANT));
    }

    public function test_ending_this_browsers_session_signs_this_browser_out(): void
    {
        $this->signInAsMember();
        $this->api->answer('DELETE', '/api/v1/people/'.$this->personId.'/signInSessions/'.$this->sessionId, 204);

        $this->delete('/portal/security/sessions/'.$this->sessionId)->assertRedirect('http://localhost');

        $this->assertNull(session(SessionSignInStore::GRANT));
    }

    public function test_a_refused_end_comes_back_in_the_apis_words(): void
    {
        $this->signInAsMember();
        $this->scriptLists();
        $other = A::id('otherDevice');
        $this->api->answer('DELETE', '/api/v1/people/'.$this->personId.'/signInSessions/'.$other, 404, A::refusal('notFound', 'There is no such session.'));

        $this->from('/portal/security')->delete('/portal/security/sessions/'.$other)->assertRedirect('http://localhost/portal/security');

        $this->get('/portal/security')->assertSee('There is no such session.')->assertDontSee('A developer\'s message the page never shows.');
        $this->assertNotNull(session(SessionSignInStore::GRANT));
    }

    public function test_signing_out_everywhere_signs_this_browser_out(): void
    {
        $this->signInAsMember();
        $this->api->answer('DELETE', '/api/v1/people/'.$this->personId.'/signInSessions', 204);

        $this->delete('/portal/security/sessions')->assertRedirect('http://localhost');

        $this->assertCount(1, $this->api->callsTo('DELETE', '/api/v1/people/'.$this->personId.'/signInSessions'));
        $this->assertNull(session(SessionSignInStore::GRANT));
    }

    public function test_a_token_is_made_through_a_reauthentication_and_shown_once(): void
    {
        $this->signInAsMember();
        $this->scriptLists();
        $made = ['personalToken' => A::personalToken('madeToken', 'Door script'), 'token' => 'theSecretTokenShownOnce'];

        $answer = $this->sendThroughReauthentication('POST', '/api/v1/people/'.$this->personId.'/personalTokens', 201, $made, '/portal/security', 'POST', '/portal/security/personalTokens', ['name' => 'Door script'], 'makePersonalToken', ['personId' => $this->personId]);

        self::assertPortalPage($answer, 201);
        $answer->assertSee('data-testid="shownOnce"', false)->assertSee('value="theSecretTokenShownOnce"', false)->assertSee('Door script');
        $this->assertSame(['name' => 'Door script'], $this->api->callsTo('POST', '/api/v1/people/'.$this->personId.'/personalTokens')[1]['body']);
        $this->assertStringNotContainsString('theSecretTokenShownOnce', (string) $this->get('/portal/security')->getContent());
        $this->assertStringNotContainsString('theSecretTokenShownOnce', (string) json_encode($this->app->make(Session::class)->all()));
    }

    public function test_the_dialog_and_its_pages_for_a_portal_form_are_drawn_in_the_portal_and_never_show_the_admin_menu(): void
    {
        $this->signInAsMember();
        $this->scriptLists();
        $tokens = '/api/v1/people/'.$this->personId.'/personalTokens';
        $this->api->answer('POST', $tokens, 403, A::refusal('reauthenticationNeeded', 'Prove it is you first.'));
        $this->api->answer('POST', '/api/v1/frontendReauthentications', 200, A::begunReauthentication());
        $this->api->answer('POST', '/api/v1/frontendReauthentications/'.A::id('reauthentication').'/answers', 204, null);
        $this->api->answer('POST', $tokens, 201, ['personalToken' => A::personalToken('madeToken', 'Door script'), 'token' => 'theSecretTokenShownOnce']);
        $this->from('/portal/security')->post('/portal/security/personalTokens', ['name' => 'Door script'])->assertRedirect('/portal/security');

        $page = $this->get('/portal/security');

        self::assertPortalPage($page);
        $page->assertSee('data-testid="confirmDialog"', false)->assertSee(A::REAUTHENTICATION_ACTION)->assertSee('action="/portal/security/personalTokens"', false)
            ->assertDontSee('data-testid="adminNavigation"', false)->assertDontSee(route('admin.home'), false);
        $this->assertSame(1, preg_match('/name="'.Reauthentications::STATE_FIELD.'" value="([A-Za-z0-9_-]+)"/', (string) $page->getContent(), $found));
        $answer = [Reauthentications::STATE_FIELD => $found[1] ?? '', Reauthentications::WAY_FIELD => 'authenticatorCode', Reauthentications::ANSWER_FIELD => '123456'];
        $this->post('/portal/security/personalTokens', $answer)->assertStatus(201)->assertSee('theSecretTokenShownOnce');
        $again = $this->post('/portal/security/personalTokens', $answer);

        self::assertPortalPage($again, 409);
        $again->assertSee('data-testid="alreadySent"', false)->assertSee('Back to your portal')->assertSee('href="'.route('portal.home').'"', false);
        $again->assertDontSee('data-testid="adminNavigation"', false);
        $nothing = $this->post('/portal/security/personalTokens', [Reauthentications::STATE_FIELD => 'notOneThatWaits'] + $answer)->assertNotFound();
        $nothing->assertSee('data-testid="nothingWaits"', false)->assertSee('data-testid="portalNavigation"', false)->assertDontSee('data-testid="adminNavigation"', false);
    }

    public function test_a_refused_token_comes_back_to_its_form_with_the_field_marked(): void
    {
        $this->signInAsMember();
        $this->scriptLists();
        $this->api->answer('POST', '/api/v1/people/'.$this->personId.'/personalTokens', 400, A::refusal('malformed', 'Give the token a name.', ['name' => 'A name is needed.']));

        $this->from('/portal/security')->post('/portal/security/personalTokens', ['name' => ''])->assertRedirect('http://localhost/portal/security');

        $page = $this->get('/portal/security');
        $page->assertSee('Give the token a name.')->assertSee('A name is needed.');
        $this->assertMatchesRegularExpression('/<input type="text" class="form-control is-invalid" id="tokenName"/', (string) $page->getContent());
    }

    public function test_revoking_a_token_says_so(): void
    {
        $this->signInAsMember();
        $this->scriptLists();
        $token = A::id('calendarToken');
        $this->api->answer('DELETE', '/api/v1/people/'.$this->personId.'/personalTokens/'.$token, 204);

        $this->delete('/portal/security/personalTokens/'.$token)->assertRedirect('http://localhost/portal/security');

        $this->assertCount(1, $this->api->callsTo('DELETE', '/api/v1/people/'.$this->personId.'/personalTokens/'.$token));
        $this->get('/portal/security')->assertSee('The token was revoked. It no longer works.');
    }

    public function test_a_token_the_api_will_not_read_is_the_refusal_page(): void
    {
        $this->withSession([SessionSignInStore::GRANT => (new TokenGrant('access', 'refresh', time() + 600))->toArray()]);
        $this->api->answer('GET', '/api/v1/tokens/current', 403, A::refusal('permissionMissing', 'You may not do that.'));
        $this->api->answer('GET', '/api/v1/organization', 200, A::organization());

        self::assertPortalPage($this->get('/portal/security')->assertSee('You may not do that.'), 403);
        $this->delete('/portal/security/sessions')->assertRedirect();
        $this->assertSame([], $this->api->callsTo('DELETE', '/api/v1/people/'.$this->personId.'/signInSessions'));
    }

    /**
     * Answer the two lists of the security page: this browser and another device, and one token.
     */
    private function scriptLists(): void
    {
        $this->api->answer('GET', '/api/v1/people/'.$this->personId.'/signInSessions', 200, A::list([
            ['id' => $this->sessionId, 'device' => 'Phone, Sample browser', 'firstSeenAt' => A::MOMENT, 'lastUsedAt' => A::MOMENT, 'current' => true],
            A::signInSession('otherDevice', self::FIREFOX),
        ]));
        $this->api->answer('GET', '/api/v1/people/'.$this->personId.'/personalTokens', 200, A::list([A::personalToken('calendarToken', 'Calendar script')]));
    }

    /**
     * The strip of tabs the sign-in and security pages share, as a page draws it.
     *
     * @param  TestResponse<Response>  $response  The page.
     */
    private static function tabsOf(TestResponse $response): string
    {
        self::assertPortalPage($response);
        if (preg_match('#<nav class="mh-tabs" aria-label="Sign-in and security" data-testid="securityTabs">.*?</nav>#s', (string) $response->getContent(), $tabs) !== 1) {
            self::fail('The page draws no strip of tabs.');
        }
        self::assertSame(1, substr_count((string) $response->getContent(), 'data-testid="securityTabs"'), 'The page draws the strip of tabs once.');

        return $tabs[0];
    }
}
