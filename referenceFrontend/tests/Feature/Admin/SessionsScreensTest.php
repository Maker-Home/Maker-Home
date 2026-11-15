<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Services\Admin\AdminFeedback;
use App\Services\SignIn\SessionSignInStore;
use Tests\Support\Admin\ContractAnswers as A;

/**
 * The admin screens for sign-in sessions (docs/design.md SEC-21, API-18, SEC-61, D188): the person's own
 * sessions and tokens, ending one or all, making a token shown once and kept nowhere, revoking one,
 * resetting another person's second factor, the API's refusals in its words, and the reset not offered to
 * a person who may not.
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
        self::assertMenuLacks($page, 'Sign-in sessions');
        self::assertMenuLacks($page, 'Reset a second factor');
        $page->assertSee('data-testid="signInAndSecurity"', false);
        $page->assertSeeInOrder(['A browser on a laptop', 'This browser', 'Sign out here', 'A browser on a phone', 'Sign out']);
        $page->assertSee('Calendar script')->assertSee('15 Apr 2030, 09:30 UTC');
        $page->assertSee('cursor=moreSessions', false);
        $page->assertSeeInOrder(['class="mh-page-header__actions"', 'data-testid="endAll"', '<summary class="btn btn-outline-danger">Sign out everywhere</summary>', 'Where you are signed in'], false);
        $page->assertSee('Revoke Calendar script?')->assertSee('data-label="Last used"', false)->assertDontSee('data-bs-toggle="modal"', false);
        $this->assertSame('secondPage', $this->api->callsTo('GET', '/api/v1/people/'.$this->personId.'/personalTokens')[0]['query']['cursor']);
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

    public function test_making_a_token_asks_for_a_proof_each_time_and_shows_it_once_and_keeps_it_nowhere(): void
    {
        $this->signInHolding([]);
        $path = '/api/v1/people/'.$this->personId.'/personalTokens';

        $answer = $this->sendThroughFreshProof('POST', $path, 201, ['personalToken' => A::personalToken('script', 'Calendar script'), 'token' => self::TOKEN], '/admin/sessions', 'POST', '/admin/sessions/personalTokens', ['name' => 'Calendar script'], 'makePersonalToken', ['personId' => $this->personId]);

        self::assertAdminPage($answer, 201);
        $answer->assertSee('value="'.self::TOKEN.'"', false)->assertSee('It is shown only this once.');
        $this->assertSame(['name' => 'Calendar script'], $this->api->callsTo('POST', $path)[1]['body']);
        $this->assertStringNotContainsString(self::TOKEN, serialize($this->app['session.store']->all()));
    }

    public function test_a_token_the_api_refuses_comes_back_with_its_field_marked(): void
    {
        $this->signInHolding([]);
        $this->api->answer('POST', '/api/v1/people/'.$this->personId.'/personalTokens', 400, A::refusal('malformed', 'The token could not be made.', ['name' => 'Say what the token is for.']));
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

    public function test_a_person_who_may_reset_finds_a_person_and_resets_through_a_proof(): void
    {
        $this->signInHolding(['members.secondFactor.reset', 'members.person.list']);
        $this->api->answer('GET', '/api/v1/people', 200, A::list([A::person('sam', 'Sample Holder')]));
        $personId = A::id('sam');

        $found = $this->get('/admin/sessions/secondFactorResets?search=Sample');

        self::assertAdminPage($found);
        self::assertMenuOffers($found, 'Reset a second factor');
        $found->assertSee('action="http://localhost/admin/sessions/secondFactorResets/'.$personId.'"', false);
        $answer = $this->sendThroughFreshProof('POST', '/api/v1/people/'.$personId.'/secondFactorResets', 204, null, '/admin/sessions/secondFactorResets', 'POST', '/admin/sessions/secondFactorResets/'.$personId, [], 'resetSecondFactor', ['personId' => $personId]);
        $answer->assertRedirect('/admin/sessions/secondFactorResets')->assertSessionHas(AdminFeedback::DONE);
    }

    public function test_resetting_ones_own_second_factor_shows_the_apis_refusal(): void
    {
        $this->signInHolding(['members.secondFactor.reset']);
        $this->api->answer('POST', '/api/v1/people/'.$this->personId.'/secondFactorResets', 422, A::refusal('ownSecondFactor', 'Another system admin resets your second factor.'));

        $this->assertBackWithRefusal($this->from('/admin/sessions/secondFactorResets')->post('/admin/sessions/secondFactorResets/'.$this->personId), '/admin/sessions/secondFactorResets', 'Another system admin resets your second factor.');
    }

    public function test_a_search_the_api_refuses_is_shown_under_the_box(): void
    {
        $this->signInHolding([]);
        $this->api->answer('GET', '/api/v1/people', 403, A::refusal('permissionMissing', 'You may not list people.'));

        $page = $this->get('/admin/sessions/secondFactorResets?search=Sample');

        self::assertAdminPage($page, 403);
        $page->assertSee('You may not list people.')->assertSee('name="search"', false);
    }

    public function test_people_found_for_a_reset_are_told_apart_by_email_and_a_reset_is_offered_only_where_there_is_one(): void
    {
        $this->signInHolding(['members.secondFactor.reset', 'members.person.list']);
        $this->api->answer('GET', '/api/v1/people', 200, A::list([
            ['id' => A::id('first'), 'name' => 'Sample Holder', 'email' => 'first@example.org', 'secondFactorSetUp' => true],
            ['id' => A::id('second'), 'name' => 'Sample Holder', 'email' => 'second@example.org', 'secondFactorSetUp' => false],
            ['id' => A::id('third'), 'name' => 'Sample Holder'],
        ]));

        $found = $this->get('/admin/sessions/secondFactorResets?search=Sample');

        self::assertAdminPage($found);
        $found->assertSeeInOrder(['Sample Holder', 'first@example.org', 'Reset the second factor', 'Sample Holder', 'second@example.org', 'No second factor to reset', 'Sample Holder', 'Reset the second factor']);
        $found->assertSee('action="http://localhost/admin/sessions/secondFactorResets/'.A::id('first').'"', false);
        $found->assertDontSee('action="http://localhost/admin/sessions/secondFactorResets/'.A::id('second').'"', false);
        $found->assertSee('action="http://localhost/admin/sessions/secondFactorResets/'.A::id('third').'"', false);
        $found->assertSee('minlength="2" maxlength="100"', false);
    }

    public function test_a_reset_of_a_person_with_no_second_factor_is_shown_in_the_apis_words(): void
    {
        $this->signInHolding(['members.secondFactor.reset']);
        $personId = A::id('third');

        $answer = $this->sendThroughFreshProof('POST', '/api/v1/people/'.$personId.'/secondFactorResets', 409, A::refusal('noSecondFactor', 'This person has no second factor to reset.'), '/admin/sessions/secondFactorResets?search=Sample', 'POST', '/admin/sessions/secondFactorResets/'.$personId, [], 'resetSecondFactor', ['personId' => $personId]);

        $answer->assertRedirect('/admin/sessions/secondFactorResets?search=Sample')->assertSessionMissing(AdminFeedback::DONE);
        $this->api->answer('GET', '/api/v1/people', 200, A::list([]));
        $this->get('/admin/sessions/secondFactorResets?search=Sample')->assertSee('data-code="noSecondFactor"', false)->assertSee('This person has no second factor to reset.');
    }
}
