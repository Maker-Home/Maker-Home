<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Http\Middleware\AnswerModal;
use App\Services\Admin\AdminFeedback;
use App\Services\Portal\BadgeSignOut;
use App\Services\SignIn\SessionSignInStore;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * The admin screens for sign-in sessions (docs/design.md SEC-21, API-18, SEC-61, D188): the person's own
 * sessions and tokens with what each can do, ending one or all, making a token shown once and kept nowhere, revoking one,
 * resetting another person's second factor from that person's page, which has no page of its own (D238),
 * and the API's refusals in its words.
 */
final class SessionsScreensTest extends AdminScreenTestCase
{
    /** A personal token as the API makes one. */
    private const string TOKEN = 'eyJpersonalTokenShownThisOnceAndNeverAgain';

    public function test_the_person_sees_their_own_sessions_and_tokens_though_they_hold_no_role_and_the_menu_leads_to_their_security_instead(): void
    {
        $this->signInHolding([]);
        $this->api->answer('GET', '/api/v1/people/'.$this->personId.'/signInSessions', 200, A::list([
            A::signInSession('thisBrowser', 'A browser on a laptop', current: true),
            A::signInSession('phone', 'A browser on a phone'),
        ], 'moreSessions'));
        $this->api->answer('GET', '/api/v1/people/'.$this->personId.'/personalTokens', 200, A::list([A::personalToken('script', 'Calendar script')]));

        $page = $this->get('/admin/sessions?tokensCursor=secondPage');

        self::assertAdminPage($page);
        $page->assertDontSee('<span class="nav-link-title">Sign-in sessions</span>', false);
        $page->assertDontSee('<span class="nav-link-title">Reset a second factor</span>', false);
        $page->assertSee('data-testid="signInAndSecurity"', false);
        $page->assertSeeInOrder(['A browser on a laptop', 'This browser', 'Sign out here', 'A browser on a phone', 'Sign out']);
        $page->assertSee('Calendar script')->assertSee('15 Apr 2030, 09:30 UTC');
        $page->assertSee('cursor=moreSessions', false);
        $page->assertSee('rel="next" data-testid="nextPage" data-mh-target="sessionsList tokensList">Next page</a>', false);
        $page->assertSee('id="sessionsList" data-mh-part', false)->assertSee('id="tokensList" data-mh-part', false);
        $page->assertSeeInOrder(['class="mh-page-header__actions"', 'data-testid="endAll"', '<summary class="btn btn-outline-danger">Sign out everywhere</summary>', 'Where you are signed in'], false);
        $page->assertSee('Revoke Calendar script?')->assertSee('data-label="Last used"', false)->assertDontSee('data-bs-toggle="modal"', false);
        $this->assertSame('secondPage', $this->api->callsTo('GET', '/api/v1/people/'.$this->personId.'/personalTokens')[0]['query']['cursor']);
    }

    public function test_the_tokens_hint_says_what_a_token_can_do_and_a_member_without_a_role_reads_nothing_of_admin_work(): void
    {
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId.'/signInSessions', 200, A::list([A::signInSession('thisBrowser', 'A browser on a laptop', current: true)]));
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId.'/personalTokens', 200, A::list([A::personalToken('script', 'Calendar script')]));
        $this->signInHolding([]);

        $member = $this->get('/admin/sessions');

        $member->assertSeeInOrder(['for="tokenName">Name</label>', '<div class="form-hint" id="tokenName-hint">'.e('A personal access token lets your own scripts do anything you can do here, including paying and, if you hold a role, your admin work. It cannot change your password, sign-in email address or second factor, or make tokens or keys. Anyone who has it can do the same until it expires or you revoke it.').' Up to 100 characters.</div>'], false);
        $member->assertDontSee('You hold an admin role. A token of yours can do your admin work.');
    }

    public function test_a_person_who_holds_a_role_reads_above_the_tokens_that_a_token_does_their_admin_work(): void
    {
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId.'/signInSessions', 200, A::list([A::signInSession('thisBrowser', 'A browser on a laptop', current: true)]));
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId.'/personalTokens', 200, A::list([A::personalToken('script', 'Calendar script')]));
        $this->signInHolding(['system.role.view']);

        $holder = $this->get('/admin/sessions');

        $holder->assertSeeInOrder(['data-testid="tokenRoleLine">You hold an admin role. A token of yours can do your admin work.</p>', 'data-testid="personalTokens"', 'data-testid="makeTokenForm"'], false);
    }

    public function test_each_token_says_what_it_can_do_from_the_servers_list_read_only_where_one_is_limited(): void
    {
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId.'/signInSessions', 200, A::list([A::signInSession('thisBrowser', 'A browser on a laptop', current: true)]));
        $this->signInHolding([]);
        $limited = ['scopes' => ['certificationsRead', 'rolePowers']] + A::personalToken('door', 'Door script');
        $this->api->answer('GET', '/api/v1/people/'.$this->personId.'/personalTokens', 200, A::list([A::personalToken('script', 'Calendar script')]));
        $this->api->answer('GET', '/api/v1/people/'.$this->personId.'/personalTokens', 200, A::list([$limited]));
        $this->api->answer('GET', '/api/v1/people/'.$this->personId.'/personalTokenScopes', 200, A::personalTokenScopes());

        $whole = $this->get('/admin/sessions')->assertOk();

        $whole->assertSeeInOrder(['<th scope="col">Name</th>', '<th scope="col">Can do</th>', 'Calendar script', 'data-label="Can do">Everything you can do</td>'], false);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/people/'.$this->personId.'/personalTokenScopes'), 'Tokens that do everything need no list.');

        $this->get('/admin/sessions')->assertOk()->assertSeeInOrder(['Door script', 'data-label="Can do">Certifications: read, with your admin work.</td>'], false);
    }

    public function test_no_view_says_a_token_or_a_key_is_kept_from_roles_money_or_others_records(): void
    {
        $old = ['act as you', 'only your own records', 'own records, never', 'cannot use your admin roles', 'cannot pay for anything', 'never what your roles', 'People only', 'for a person only', 'only to people', 'You can only give a key permissions you have yourself'];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(resource_path('views'), \FilesystemIterator::SKIP_DOTS));
        $found = [];
        foreach ($files as $file) {
            if (! $file instanceof \SplFileInfo || ! str_ends_with($file->getFilename(), '.blade.php')) {
                continue;
            }
            $text = (string) file_get_contents($file->getPathname());
            foreach ($old as $phrase) {
                if (stripos($text, $phrase) !== false) {
                    $found[] = $file->getFilename().': '.$phrase;
                }
            }
        }

        $this->assertSame([], $found);
    }

    public function test_ending_another_session_keeps_this_browser_signed_in(): void
    {
        $this->signInHolding([]);
        $this->api->answer('DELETE', '/api/v1/people/'.$this->personId.'/signInSessions/'.A::id('phone'), 204);

        $answer = $this->delete('/admin/sessions/'.A::id('phone'));

        $answer->assertRedirect('/admin/sessions')->assertSessionHas(AdminFeedback::DONE);
        $answer->assertSessionHas(SessionSignInStore::GRANT);
    }

    public function test_ending_this_browsers_session_signs_it_out_here_too(): void
    {
        $this->signInHolding([]);
        $this->api->answer('DELETE', '/api/v1/people/'.$this->personId.'/signInSessions/'.$this->sessionId, 204);

        $answer = $this->delete('/admin/sessions/'.$this->sessionId);

        $answer->assertRedirect('/')->assertSessionMissing(SessionSignInStore::GRANT);
    }

    public function test_signing_out_everywhere_ends_every_session_and_this_browsers(): void
    {
        $this->signInHolding([]);
        $this->api->answer('DELETE', '/api/v1/people/'.$this->personId.'/signInSessions', 204);

        $answer = $this->delete('/admin/sessions');

        $answer->assertRedirect('/')->assertSessionMissing(SessionSignInStore::GRANT);
        $this->assertCount(1, $this->api->callsTo('DELETE', '/api/v1/people/'.$this->personId.'/signInSessions'));
    }

    public function test_a_session_the_api_does_not_find_is_shown_in_its_words(): void
    {
        $this->signInHolding([]);
        $this->api->answer('DELETE', '/api/v1/people/'.$this->personId.'/signInSessions/'.A::id('gone'), 404, A::refusal('notFound', 'There is no such session.'));
        $this->api->answer('GET', '/api/v1/people/'.$this->personId.'/signInSessions', 200, A::list([]));
        $this->api->answer('GET', '/api/v1/people/'.$this->personId.'/personalTokens', 200, A::list([]));

        $this->assertBackWithRefusal($this->from('/admin/sessions')->delete('/admin/sessions/'.A::id('gone')), '/admin/sessions', 'There is no such session.');
    }

    public function test_making_a_token_asks_for_a_reauthentication_each_time_and_shows_it_once_and_keeps_it_nowhere(): void
    {
        $this->signInHolding([]);
        $path = '/api/v1/people/'.$this->personId.'/personalTokens';

        $answer = $this->sendThroughReauthentication('POST', $path, 201, ['personalToken' => A::personalToken('script', 'Calendar script'), 'token' => self::TOKEN], '/admin/sessions', 'POST', '/admin/sessions/personalTokens', ['name' => 'Calendar script'], 'makePersonalToken', ['personId' => $this->personId]);

        self::assertAdminPage($answer, 201);
        $answer->assertSee('value="'.self::TOKEN.'"', false)->assertSee('It is shown only this once.');
        $this->assertSame(['name' => 'Calendar script'], $this->api->callsTo('POST', $path)[1]['body']);
        $this->assertStringNotContainsString(self::TOKEN, serialize($this->app['session.store']->all()));
    }

    public function test_a_token_the_api_refuses_comes_back_with_its_field_marked(): void
    {
        $this->signInHolding([]);
        $this->api->answer('POST', '/api/v1/people/'.$this->personId.'/personalTokens', 400, A::refusal('malformed', 'The token could not be created.', ['name' => 'Say what the token is for.']));
        $this->api->answer('GET', '/api/v1/people/'.$this->personId.'/signInSessions', 200, A::list([]));
        $this->api->answer('GET', '/api/v1/people/'.$this->personId.'/personalTokens', 200, A::list([]));

        $this->assertBackWithRefusal($this->from('/admin/sessions')->post('/admin/sessions/personalTokens', ['name' => '']), '/admin/sessions', 'Say what the token is for.', 'tokenName');
    }

    public function test_revoking_a_token_names_it(): void
    {
        $this->signInHolding([]);
        $path = '/api/v1/people/'.$this->personId.'/personalTokens/'.A::id('script');
        $this->api->answer('DELETE', $path, 204);

        $this->delete('/admin/sessions/personalTokens/'.A::id('script'))->assertRedirect('/admin/sessions')->assertSessionHas(AdminFeedback::DONE, 'The token was revoked. It no longer works.');
        $this->assertCount(1, $this->api->callsTo('DELETE', $path));
    }

    public function test_a_reset_made_from_a_persons_page_through_a_reauthentication_leads_back_to_that_page(): void
    {
        $this->signInHolding(['members.secondFactor.reset', 'members.person.view', 'members.personPhoto.view', 'members.privatePhoto.view']);
        $personId = A::id('sam');
        $page = '/admin/people/'.$personId;

        $answer = $this->sendThroughReauthentication('POST', '/api/v1/people/'.$personId.'/secondFactors/reset', 204, null, $page, 'POST', '/admin/sessions/secondFactorResets/'.$personId, [], 'resetSecondFactor', ['personId' => $personId]);

        $answer->assertRedirect('http://localhost'.$page)->assertSessionHas(AdminFeedback::DONE);
    }

    public function test_resetting_ones_own_second_factor_shows_the_apis_refusal_on_ones_own_page(): void
    {
        $this->signInHolding(['members.secondFactor.reset']);
        $this->api->answer('POST', '/api/v1/people/'.$this->personId.'/secondFactors/reset', 422, A::refusal('ownSecondFactor', 'Another system admin resets your second factor.'));
        $page = '/admin/people/'.$this->personId;

        $this->from($page)->post('/admin/sessions/secondFactorResets/'.$this->personId)->assertRedirect($page)->assertSessionHas(AdminFeedback::REFUSAL);
        $this->assertSame('Another system admin resets your second factor.', session(AdminFeedback::REFUSAL.'.message'));
    }

    public function test_the_page_that_searched_for_a_person_to_reset_and_the_list_of_memberships_are_gone(): void
    {
        $this->signInHolding(['members.secondFactor.reset', 'members.person.identify', 'members.personList.view', 'members.membership.view', 'members.referral.view']);

        $this->get('/admin/sessions/secondFactorResets?search=Sample')->assertNotFound();
        $this->get('/admin/memberships')->assertNotFound();
        $this->get('/admin/memberships?standing=good')->assertNotFound();
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/people'));
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/memberships'));
    }

    public function test_signing_out_another_device_and_revoking_a_token_act_in_place_and_what_signs_out_here_or_shows_a_secret_is_a_page(): void
    {
        $this->signInHolding([]);
        $sessions = '/api/v1/people/'.$this->personId.'/signInSessions';
        $tokens = '/api/v1/people/'.$this->personId.'/personalTokens';
        $this->api->answer('GET', $sessions, 200, A::list([A::signInSession('thisBrowser', 'A browser on a laptop', current: true), A::signInSession('phone', 'A browser on a phone')]));
        $this->api->answer('GET', $tokens, 200, A::list([A::personalToken('script', 'Calendar script')]));
        $this->api->answer('DELETE', $sessions.'/'.A::id('phone'), 204);
        $this->api->answer('GET', $sessions, 200, A::list([A::signInSession('thisBrowser', 'A browser on a laptop', current: true)]));
        $this->api->answer('GET', $tokens, 200, A::list([A::personalToken('script', 'Calendar script')]));
        $this->api->answer('DELETE', $tokens.'/'.A::id('script'), 204);
        $this->api->answer('GET', $sessions, 200, A::list([A::signInSession('thisBrowser', 'A browser on a laptop', current: true)]));
        $this->api->answer('GET', $tokens, 200, A::list([]));
        $from = 'http://localhost/admin/sessions';

        $page = (string) $this->get('/admin/sessions')->assertOk()->getContent();
        $this->call('DELETE', '/admin/sessions/'.A::id('phone'), [], [], [], InPlace::pressed('sessionsList', $from))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, $from);
        $ended = (string) $this->get('/admin/sessions', InPlace::read('sessionsList'))->assertOk()->getContent();
        $this->call('DELETE', '/admin/sessions/personalTokens/'.A::id('script'), [], [], [], InPlace::pressed('tokensList', $from))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, $from);
        $revoked = (string) $this->get('/admin/sessions', InPlace::read('tokensList'))->assertOk()->getContent();

        $this->assertStringContainsString('action="http://localhost/admin/sessions/'.A::id('phone').'" data-mh-target="sessionsList">', $page);
        $this->assertMatchesRegularExpression('#/admin/sessions/'.A::id('thisBrowser').'" data-mh-sign-out(="")?\s*>#', $page, 'Sign out here signs this browser out, so it is marked a sign-out.');
        $this->assertMatchesRegularExpression('#action="http://localhost/admin/sessions"\s*data-mh-sign-out(="")?\s*>#', $page, 'Sign out everywhere is marked a sign-out.');
        $this->assertMatchesRegularExpression('#novalidate(="")? data-mh-shown-once(="")? data-testid="makeTokenForm"#', $page, 'Making a token shows its secret once, on a page of its own.');
        $this->assertStringNotContainsString('A browser on a phone', InPlace::part($ended, 'sessionsList'));
        $this->assertStringContainsString('data-mh-notice data-testid="done">That device is signed out.</div>', $ended);
        $this->assertStringContainsString('data-testid="noTokens"', InPlace::part($revoked, 'tokensList'));
        $this->assertStringContainsString('data-mh-notice data-testid="done">The token was revoked. It no longer works.</div>', $revoked);
        $this->assertCount(1, $this->api->callsTo('DELETE', $sessions.'/'.A::id('phone')), 'The device is signed out once.');
        $this->assertCount(1, $this->api->callsTo('DELETE', $tokens.'/'.A::id('script')), 'The token is revoked once.');
    }

    public function test_ending_this_browsers_session_from_the_admins_page_revokes_the_phones_badge_first_and_another_devices_does_not(): void
    {
        $this->signInHolding([]);
        $phone = A::id('thisPhone');
        $revoke = '/api/v1/people/'.$this->personId.'/badgeEnrollments/'.$phone;
        $this->api->answer('DELETE', '/api/v1/people/'.$this->personId.'/signInSessions/'.A::id('phone'), 204);
        $this->api->answer('DELETE', $revoke, 200, ['id' => $phone, 'etag' => '"re11810156e467306aa6fc9175f6d88e2"', 'name' => 'Phone', 'createdAt' => A::MOMENT, 'lastUsedAt' => null, 'revokedAt' => A::MOMENT]);
        $this->api->answer('DELETE', '/api/v1/people/'.$this->personId.'/signInSessions/'.$this->sessionId, 204);

        $this->delete('/admin/sessions/'.A::id('phone'), [BadgeSignOut::FIELD => $phone])->assertRedirect('/admin/sessions');
        $this->assertSame([], $this->api->callsTo('DELETE', $revoke), 'Another device signed out revokes no badge of this phone.');
        $this->delete('/admin/sessions/'.$this->sessionId, [BadgeSignOut::FIELD => $phone])->assertRedirect('/');

        $this->assertCount(1, $this->api->callsTo('DELETE', $revoke));
        $last = $this->api->calls[array_key_last($this->api->calls) - 1];
        $this->assertSame('DELETE '.$revoke, $last['method'].' '.$last['path'], 'It is revoked just before the session ends.');
    }
}
