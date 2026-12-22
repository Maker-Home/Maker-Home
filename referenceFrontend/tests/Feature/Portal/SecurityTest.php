<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Http\Controllers\Portal\Security\MakePersonalToken;
use App\Http\Controllers\Portal\Security\ShowSecurity;
use App\Http\Middleware\RespondToModal;
use App\Services\Admin\Reauthentications;
use App\Services\Portal\BadgeSignOut;
use App\Services\SignIn\SessionSignInStore;
use App\Support\SignIn\TokenGrant;
use Illuminate\Contracts\Session\Session;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * The portal's security page (App\Http\Controllers\Portal\Security): where the person is signed in,
 * ending one session or all, the phones with their badge and revoking one, personal tokens made through
 * the dialog that confirms it is you and revoked, each with what it can do and made with everything or only
 * what the server's list lets the person choose, and the way to the portal's sign-in security pages
 * (docs/design.md POR-5, POR-16, SEC-21, API-18, ACC-28). Signing this browser out revokes the phone's
 * badge that the form names, before the sign-in ends.
 */
final class SecurityTest extends PortalTestCase
{
    /**
     * Give the list of the person's phones, which a test scripts itself only to say something else: none.
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId.'/badgeEnrollments', 200, A::list([]));
    }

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
        $response->assertDontSee(self::FIREFOX)->assertSee('id="endSession-'.A::id('otherDevice').'Title">Sign out on Firefox on Linux?</h3>', false);
        $response->assertSeeInOrder(['data-testid="signInSessions"', 'data-testid="personalTokens"', 'Personal access tokens, for your own scripts', 'Calendar script', 'data-testid="makeTokenForm"'], false);
        $response->assertSee('You may be asked to confirm it is you. The token is shown once, on the next page.');
        $response->assertSee('data-label="Last used"', false)->assertSee('data-actions', false);
        $response->assertDontSee('returnTo=%2Fportal%2Fsecurity', false)->assertDontSee('Change how you sign in');
        $this->assertMatchesRegularExpression('#<form method="post" action="http://localhost/portal/security/sessions/'.$this->signInSessionId.'" data-mh-page(="")?\s+data-mh-sign-out(="")?\s*>#', $html);
        $this->assertDoesNotMatchRegularExpression('#<form method="post" action="http://localhost/portal/security/sessions/'.A::id('otherDevice').'"\s+data-mh-sign-out#', $html, 'Ending another browser\'s sign-in does not sign this one out.');
    }

    public function test_the_tokens_hint_says_what_a_token_can_do_and_a_member_without_a_role_reads_nothing_of_admin_work(): void
    {
        $this->signInAsMember();
        $this->scriptLists();

        $member = $this->get('/portal/security');

        $member->assertSeeInOrder(['for="tokenName">Name</label>', '<div class="form-hint" id="tokenName-hint">'.e('A personal access token lets your own scripts do anything you can do here, including paying and, if you hold a role, your admin work. It cannot change your password, sign-in email address or second factor, or make tokens or keys. Anyone who has it can do the same until it expires or you revoke it.').'</div>'], false);
        $member->assertDontSee('You hold an admin role. A token of yours can do your admin work.');
    }

    public function test_a_person_who_holds_a_role_reads_above_the_tokens_that_a_token_does_their_admin_work(): void
    {
        $this->signInAsMember(permissions: ['system.role.view']);
        $this->scriptLists();

        $holder = $this->get('/portal/security');

        $holder->assertSeeInOrder(['data-testid="personalTokens"', 'data-testid="tokenRoleLine">You hold an admin role. A token of yours can do your admin work.</p>', 'Calendar script', 'data-testid="makeTokenForm"'], false);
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
        $this->assertStringContainsString('Your badge stops working on every phone.', $box);
        $this->assertStringContainsString('data-mh-modal-close>Stay signed in</a>', $box);
        $this->assertStringContainsString('<button type="submit" class="btn btn-danger">Sign out everywhere</button>', $box);
        $this->assertStringNotContainsString('data-bs-toggle', $html, 'Nothing needs the kit\'s own script to open.');
    }

    public function test_the_page_and_how_you_sign_in_share_a_strip_of_tabs_that_leads_each_to_the_other(): void
    {
        $this->signInAsMember();
        $this->scriptLists();
        $this->api->respond('GET', '/api/v1/people/'.$this->personId.'/signInSecurity', 200, [
            'etag' => '"r947a2c5eb5d20d4fdb1bf5ec5771c825"',
            'signInAddress' => 'member@example.org',
            'hasPassword' => true,
            'minPasswordLength' => 12,
            'suggestedPasswordLength' => 16,
            'signInAddressChangeWaitsUntil' => null,
        ]);
        $this->api->respond('GET', '/api/v1/people/'.$this->personId.'/secondFactors', 200, ['etag' => '"r3b6c3af503a0aa87100350cd00e492cf"', 'authenticators' => [], 'passkeys' => [], 'unusedRecoveryCodes' => 0, 'setUpDue' => false]);

        $sessions = self::tabsOf($this->get('/portal/security'));
        $signIn = self::tabsOf($this->get('/portal/security/sign-in'));

        $tab = static fn (string $href, string $label, bool $shown): string => '#<a href="'.preg_quote($href, '#').'" data-mh-target="tabHead tabStrip tabPanel" data-mh-tab\s+id="[^"]+"\s*'.($shown ? 'aria-current="page"\s*' : '').'>'.$label.'</a>#';
        $this->assertMatchesRegularExpression($tab('http://localhost/portal/security/sign-in', 'How you sign in', false), $sessions);
        $this->assertMatchesRegularExpression($tab('http://localhost/portal/security', 'Where you are signed in', true), $sessions);
        $this->assertMatchesRegularExpression($tab('http://localhost/portal/security/sign-in', 'How you sign in', true), $signIn);
        $this->assertMatchesRegularExpression($tab('http://localhost/portal/security', 'Where you are signed in', false), $signIn);
        $this->assertSame(1, substr_count($sessions, 'aria-current'), 'The page marks one tab.');
        $this->assertSame(1, substr_count($signIn, 'aria-current'), 'The page marks one tab.');
        $this->assertStringNotContainsString('#tokensTitle', $sessions.$signIn, 'No tab jumps to a heading of a page.');
        $this->assertStringNotContainsString('Personal access tokens', $sessions.$signIn);
    }

    public function test_each_list_pages_in_place_keeping_the_others_and_its_own_tab_draws_them_all_again(): void
    {
        $this->signInAsMember();
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId.'/signInSessions', 200, A::list([A::signInSession('otherDevice', self::FIREFOX)], 'nextSessions'));
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId.'/personalTokens', 200, ['previousCursor' => 'previousTokens'] + A::list([A::personalToken('calendarToken', 'Calendar script')], 'nextTokens'));
        $next = 'http://localhost/portal/security?tokensCursor=nextTokens&amp;cursor=nextSessions';

        $first = (string) $this->get('/portal/security?tokensCursor=nextTokens')->assertOk()->getContent();
        $this->assertStringContainsString('<a class="page-link" href="'.$next.'" rel="next" data-testid="nextPage" data-mh-target="'.ShowSecurity::SESSIONS.'">Next page</a>', InPlace::part($first, ShowSecurity::SESSIONS));
        $this->assertStringContainsString('data-mh-target="'.ShowSecurity::TOKENS.'">First page</a>', InPlace::part($first, ShowSecurity::TOKENS));
        $this->assertStringNotContainsString('makeTokenForm', InPlace::part($first, ShowSecurity::TOKENS), 'What is typed to make a token stays as the list pages.');

        $parts = InPlace::parts((string) $this->get(html_entity_decode($next), InPlace::read(ShowSecurity::SESSIONS))->assertOk()->getContent(), ShowSecurity::SESSIONS.' '.ShowSecurity::PHONES.' '.ShowSecurity::TOKENS);
        $this->assertStringContainsString('Firefox on Linux', $parts[ShowSecurity::SESSIONS]);
        $this->assertSame(['cursor' => 'nextSessions'], array_intersect_key($this->api->callsTo('GET', '/api/v1/people/'.$this->personId.'/signInSessions')[1]['query'], ['cursor' => true]));
        $this->assertSame('nextTokens', $this->api->callsTo('GET', '/api/v1/people/'.$this->personId.'/personalTokens')[1]['query']['cursor'] ?? null, 'The other list stays on its page.');
    }

    public function test_a_list_the_api_refuses_is_the_refusal_page_in_its_words(): void
    {
        $this->signInAsMember();
        $this->api->respond('GET', '/api/v1/people/'.$this->personId.'/signInSessions', 429, A::refusal('overLimit', 'Too many requests just now.'));
        // The page's lists are read together, so the others are answered too.
        $this->scriptLists();

        self::assertPortalPage($this->get('/portal/security')->assertSee('Too many requests. Wait 60 seconds and reload.'), 429);
    }

    public function test_signing_out_another_browser_and_revoking_a_token_act_in_place_and_draw_their_own_list_again(): void
    {
        $this->signInAsMember();
        $other = A::id('otherDevice');
        $token = A::id('calendarToken');
        $this->api->respond('DELETE', '/api/v1/people/'.$this->personId.'/signInSessions/'.$other, 204);
        $this->api->respond('DELETE', '/api/v1/people/'.$this->personId.'/personalTokens/'.$token, 204);
        $presses = [
            ['/portal/security/sessions/'.$other, ShowSecurity::SESSIONS],
            ['/portal/security/personal-tokens/'.$token, ShowSecurity::TOKENS],
        ];

        $parts = [];
        foreach ($presses as [$address, $part]) {
            $this->api->respond('GET', '/api/v1/people/'.$this->personId.'/signInSessions', 200, A::list([
                ['id' => $this->signInSessionId, 'etag' => '"rbdab0f50164d81c556488bc55f089136"', 'device' => 'Phone, Sample browser', 'firstSeenAt' => A::MOMENT, 'lastUsedAt' => A::MOMENT, 'current' => true],
            ]));
            $this->api->respond('GET', '/api/v1/people/'.$this->personId.'/personalTokens', 200, A::list([]));
            $this->call('DELETE', $address, [], [], [], InPlace::pressed($part, 'http://localhost/portal/security'))
                ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, 'http://localhost/portal/security');
            $html = (string) $this->get('/portal/security', InPlace::read($part))->assertOk()->getContent();
            $this->assertStringNotContainsString('data-testid="done"', $html, 'The list drawn again is the answer, and nothing is said.');
            $parts[] = InPlace::part($html, $part);
        }

        $this->assertCount(1, $this->api->callsTo('DELETE', '/api/v1/people/'.$this->personId.'/signInSessions/'.$other));
        $this->assertCount(1, $this->api->callsTo('DELETE', '/api/v1/people/'.$this->personId.'/personalTokens/'.$token));
        $this->assertStringNotContainsString('Firefox on Linux', $parts[0]);
        $this->assertStringContainsString('You have created no personal access tokens.', $parts[1]);
        $this->assertNotNull(session(SessionSignInStore::GRANT), 'This browser stays signed in.');
    }

    public function test_with_script_off_each_lands_back_on_the_page(): void
    {
        $this->signInAsMember();
        $other = A::id('otherDevice');
        $token = A::id('calendarToken');
        $this->api->respond('DELETE', '/api/v1/people/'.$this->personId.'/signInSessions/'.$other, 204);
        $this->api->respond('DELETE', '/api/v1/people/'.$this->personId.'/personalTokens/'.$token, 204);

        $this->delete('/portal/security/sessions/'.$other)->assertRedirect('http://localhost/portal/security');
        $this->delete('/portal/security/personal-tokens/'.$token)->assertRedirect('http://localhost/portal/security');

        $this->assertCount(1, $this->api->callsTo('DELETE', '/api/v1/people/'.$this->personId.'/signInSessions/'.$other));
        $this->assertCount(1, $this->api->callsTo('DELETE', '/api/v1/people/'.$this->personId.'/personalTokens/'.$token));
        $this->assertNotNull(session(SessionSignInStore::GRANT));
    }

    public function test_ending_this_browsers_session_signs_this_browser_out(): void
    {
        $this->signInAsMember();
        $this->api->respond('DELETE', '/api/v1/people/'.$this->personId.'/signInSessions/'.$this->signInSessionId, 204);

        $this->delete('/portal/security/sessions/'.$this->signInSessionId)->assertRedirect('http://localhost');

        $this->assertNull(session(SessionSignInStore::GRANT));
    }

    public function test_a_refused_revoke_is_drawn_in_the_tokens_list_in_the_apis_words(): void
    {
        $this->signInAsMember();
        $this->scriptLists();
        $token = A::id('calendarToken');
        $this->api->respond('DELETE', '/api/v1/people/'.$this->personId.'/personalTokens/'.$token, 429, A::refusal('overLimit', 'Too many requests. Try again in a minute.'));

        $this->call('DELETE', '/portal/security/personal-tokens/'.$token, [], [], [], InPlace::pressed(ShowSecurity::TOKENS, 'http://localhost/portal/security'));
        $part = InPlace::part((string) $this->get('/portal/security', InPlace::read(ShowSecurity::TOKENS))->assertOk()->getContent(), ShowSecurity::TOKENS);

        $this->assertStringContainsString('Too many requests. Try again in a minute.', $part);
        $this->assertStringContainsString('Calendar script', $part);
        $this->assertNotNull(session(SessionSignInStore::GRANT));
    }

    public function test_signing_out_everywhere_signs_this_browser_out(): void
    {
        $this->signInAsMember();
        $this->api->respond('DELETE', '/api/v1/people/'.$this->personId.'/signInSessions', 204);

        $this->delete('/portal/security/sessions')->assertRedirect('http://localhost');

        $this->assertCount(1, $this->api->callsTo('DELETE', '/api/v1/people/'.$this->personId.'/signInSessions'));
        $this->assertNull(session(SessionSignInStore::GRANT));
    }

    public function test_a_token_is_made_through_a_reauthentication_and_shown_once(): void
    {
        $this->signInAsMember();
        $this->scriptLists();
        $made = ['personalToken' => A::personalToken('madeToken', 'Door script'), 'token' => 'theSecretTokenShownOnce'];

        $answer = $this->sendThroughReauthentication('POST', '/api/v1/people/'.$this->personId.'/personalTokens', 201, $made, '/portal/security', 'POST', '/portal/security/personal-tokens', ['name' => 'Door script'], 'makePersonalToken', ['personId' => $this->personId]);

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
        $this->api->respond('POST', $tokens, 403, A::refusal('reauthenticationNeeded', 'Prove it is you first.'));
        $this->api->respond('POST', '/api/v1/frontendReauthentications', 200, A::begunReauthentication());
        $this->api->respond('POST', '/api/v1/frontendReauthentications/'.A::id('reauthentication').'/answers', 204, null);
        $this->api->respond('POST', $tokens, 201, ['personalToken' => A::personalToken('madeToken', 'Door script'), 'token' => 'theSecretTokenShownOnce']);
        $this->from('/portal/security')->post('/portal/security/personal-tokens', ['name' => 'Door script'])->assertRedirect('/portal/security');

        $page = $this->get('/portal/security');

        self::assertPortalPage($page);
        $page->assertSee('data-testid="confirmDialog"', false)->assertSee(A::REAUTHENTICATION_ACTION)->assertSee('action="/portal/security/personal-tokens"', false)
            ->assertDontSee('data-testid="adminNavigation"', false)->assertDontSee('href="'.route('admin.home').'"', false);
        $this->assertSame(1, preg_match('/name="'.Reauthentications::STATE_FIELD.'" value="([A-Za-z0-9_-]+)"/', (string) $page->getContent(), $found));
        $answer = [Reauthentications::STATE_FIELD => $found[1] ?? '', Reauthentications::WAY_FIELD => 'authenticatorCode', Reauthentications::ANSWER_FIELD => '123456'];
        $this->post('/portal/security/personal-tokens', $answer)->assertStatus(201)->assertSee('theSecretTokenShownOnce');
        $again = $this->post('/portal/security/personal-tokens', $answer);

        self::assertPortalPage($again, 409);
        $again->assertSee('data-testid="alreadySent"', false)->assertSee('Back to your portal')->assertSee('href="'.route('portal.home').'"', false);
        $again->assertDontSee('data-testid="adminNavigation"', false);
        $nothing = $this->post('/portal/security/personal-tokens', [Reauthentications::STATE_FIELD => 'notOneThatWaits'] + $answer)->assertNotFound();
        $nothing->assertSee('data-testid="nothingWaits"', false)->assertSee('data-testid="portalNavigation"', false)->assertDontSee('data-testid="adminNavigation"', false);
    }

    public function test_a_refused_token_comes_back_to_its_form_with_the_field_marked(): void
    {
        $this->signInAsMember();
        $this->scriptLists();
        $this->api->respond('POST', '/api/v1/people/'.$this->personId.'/personalTokens', 400, A::refusal('invalidArgument', 'Give the token a name.', ['name' => 'A name is needed.']));

        $this->from('/portal/security')->post('/portal/security/personal-tokens', ['name' => ''])->assertRedirect('http://localhost/portal/security');

        $page = $this->get('/portal/security');
        $page->assertSee('Give the token a name.')->assertSee('A name is needed.');
        $this->assertMatchesRegularExpression('/<input type="text" class="form-control is-invalid" id="tokenName"/', (string) $page->getContent());
    }

    public function test_the_form_asks_what_a_token_can_do_from_the_servers_list_with_everything_chosen_at_first(): void
    {
        $this->signInAsMember();
        $this->scriptLists();

        $html = (string) $this->get('/portal/security')->assertOk()->getContent();

        $form = self::between($html, 'data-testid="makeTokenForm"', '</form>');
        $this->assertMatchesRegularExpression('#<input class="form-check-input" type="radio" name="choice" value="everything"\s+checked#', $form);
        $this->assertMatchesRegularExpression('#<input class="form-check-input" type="radio" name="choice" value="chosen"\s*>#', $form);
        $this->assertStringContainsString('<legend class="form-label">What it can do</legend>', $form);
        $this->assertStringContainsString('It can do anything you can do here, including paying and, if you hold a role, your admin work.', $form);
        $this->assertStringContainsString('data-mh-shown-when="choice:chosen"', $form);
        $this->assertStringContainsString('assets/formFits.js', $html);
        $this->assertSame(8, substr_count($form, 'data-testid="tokenArea"'), 'One row for each area the server lists.');
        $this->assertStringContainsString('for="tokenArea-members">Members</label>', $form);
        $this->assertStringContainsString('Read people, their memberships, households and agreements, as far as the person may.', $form);
        $this->assertSame(['Members', 'Money', 'Events', 'Certifications', 'Access', 'Messages', 'Reports', 'System'], preg_match_all('#for="tokenArea-\w+">(\w+)</label>#', $form, $names) > 0 ? $names[1] : []);
        $this->assertMatchesRegularExpression('#<select class="form-select" id="tokenArea-events" name="areas\[events\]"[^>]*>\s*<option value=""\s+selected\s*>No access</option>\s*<option value="eventsRead"\s*>Read</option>\s*<option value="eventsChange"\s*>Read and change</option>#', $form);
        $this->assertStringContainsString('Include your admin work', $form);
        $this->assertStringContainsString('What your roles let you do, in the areas chosen above.', $form);
        $this->assertStringNotContainsString('You hold no role.', $form);
        $this->assertStringContainsString('<p class="form-hint">You may be asked to confirm it is you. The token is shown once, on the next page.</p>', $form, 'The form\'s other words stay.');
    }

    public function test_an_entry_the_person_cannot_use_is_drawn_disabled_with_why(): void
    {
        $this->signInAsMember();
        $this->scriptLists();
        $this->api->respond('GET', '/api/v1/people/'.$this->personId.'/personalTokenScopes', 200, A::personalTokenScopes(['certificationsChange', 'systemRead', 'systemChange', 'rolePowers']));

        $form = self::between((string) $this->get('/portal/security')->assertOk()->getContent(), 'data-testid="makeTokenForm"', '</form>');

        $this->assertMatchesRegularExpression('#<option value="certificationsRead"\s*>Read</option>\s*<option value="certificationsChange"\s+disabled\s*>Read and change</option>#', $form);
        $this->assertStringContainsString('<span data-testid="tokenAreaCannot">You can&#039;t change certifications yourself.</span>', $form);
        $this->assertMatchesRegularExpression('#<option value="systemRead"\s+disabled\s*>Read</option>#', $form);
        $this->assertStringContainsString('You can&#039;t read the system yourself.', $form);
        $this->assertMatchesRegularExpression('#<input class="form-check-input" type="checkbox" name="include\[\]" value="rolePowers"[^>]*disabled#', $form);
        $this->assertStringContainsString('You hold no role.', $form);
        $this->assertDoesNotMatchRegularExpression('#value="eventsChange"\s+disabled#', $form, 'What the person can use stays open.');
    }

    public function test_what_each_choice_sends(): void
    {
        $this->signInAsMember();
        $this->scriptLists();
        $sent = function (array $form): mixed {
            $this->api->respond('POST', '/api/v1/people/'.$this->personId.'/personalTokens', 201, ['personalToken' => A::personalToken('madeToken', 'Door script'), 'token' => 'theSecretTokenShownOnce']);
            $this->post('/portal/security/personal-tokens', ['name' => 'Door script'] + $form)->assertStatus(201);
            $calls = $this->api->callsTo('POST', '/api/v1/people/'.$this->personId.'/personalTokens');
            $last = end($calls);

            return $last === false ? null : $last['body'];
        };

        $this->assertSame(['name' => 'Door script'], $sent(['choice' => 'everything', 'areas' => ['events' => 'eventsChange']]), 'Everything sends no scopes.');
        $this->assertSame(['name' => 'Door script', 'scopes' => ['eventsRead']], $sent(['choice' => 'chosen', 'areas' => ['members' => '', 'events' => 'eventsRead']]));
        $this->assertSame(['name' => 'Door script', 'scopes' => ['eventsChange']], $sent(['choice' => 'chosen', 'areas' => ['events' => 'eventsChange']]), 'Read and change sends the changing entry alone.');
        $this->assertSame(['name' => 'Door script', 'scopes' => ['eventsChange', 'moneyRead', 'rolePowers']], $sent(['choice' => 'chosen', 'areas' => ['events' => 'eventsChange', 'money' => 'moneyRead'], 'include' => ['rolePowers']]));
    }

    public function test_a_choice_of_no_area_is_refused_on_the_page_and_nothing_is_sent(): void
    {
        $this->signInAsMember();
        $this->scriptLists();

        $this->from('/portal/security')->post('/portal/security/personal-tokens', ['name' => 'Door script', 'choice' => 'chosen', 'areas' => ['members' => '', 'events' => ''], 'include' => ['rolePowers']])
            ->assertRedirect('http://localhost/portal/security');

        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/people/'.$this->personId.'/personalTokens'));
        $form = self::between((string) $this->get('/portal/security')->getContent(), 'data-testid="makeTokenForm"', '</form>');
        $this->assertStringContainsString('<div class="invalid-feedback d-block" id="tokenChoiceError" data-testid="tokenChoiceError">'.MakePersonalToken::NO_AREA.'</div>', $form);
        $this->assertMatchesRegularExpression('#name="choice" value="chosen"\s+checked#', $form, 'What was chosen stays.');
        $this->assertStringContainsString('value="Door script"', $form);
    }

    public function test_a_choice_the_server_refuses_is_drawn_at_the_field_set_in_its_words(): void
    {
        $this->signInAsMember();
        $this->scriptLists();
        $words = 'You can\'t give a token Certifications: read and change, because you can\'t change certifications yourself.';
        $this->api->respond('POST', '/api/v1/people/'.$this->personId.'/personalTokens', 422, A::refusal('permissionNotHeld', $words, ['scopes' => $words]));

        $this->from('/portal/security')->post('/portal/security/personal-tokens', ['name' => 'Door script', 'choice' => 'chosen', 'areas' => ['certifications' => 'certificationsChange']])
            ->assertRedirect('http://localhost/portal/security');

        $page = (string) $this->get('/portal/security')->getContent();
        $this->assertStringContainsString('id="tokenChoiceError" data-testid="tokenChoiceError">'.e($words).'</div>', self::between($page, 'data-testid="tokenChoice"', '</fieldset>'));
        $this->assertSame(1, substr_count($page, e($words)), 'The words are drawn once, at the field set.');
    }

    public function test_each_token_says_what_it_can_do(): void
    {
        $this->signInAsMember();
        $everything = A::personalToken('calendarToken', 'Calendar script');
        $areas = ['scopes' => ['moneyRead', 'eventsChange']] + A::personalToken('doorToken', 'Door script');
        $admin = ['scopes' => ['membersRead', 'rolePowers']] + A::personalToken('adminToken', 'Admin script');
        $this->api->respond('GET', '/api/v1/people/'.$this->personId.'/personalTokens', 200, A::list([$everything, $areas, $admin]));
        $this->scriptLists();

        $response = $this->get('/portal/security')->assertOk();

        $response->assertSeeInOrder(['data-testid="personalTokens"', '<th scope="col">Name</th>', '<th scope="col">Can do</th>', '<th scope="col">Created</th>'], false);
        $response->assertSeeInOrder([
            'Calendar script', 'data-testid="tokenCanDo" data-label="Can do">Everything you can do</td>',
            'Door script', 'data-testid="tokenCanDo" data-label="Can do">Money: read. Events: read and change.</td>',
            'Admin script', 'data-testid="tokenCanDo" data-label="Can do">Members: read, with your admin work.</td>',
        ], false);
    }

    public function test_a_token_the_api_will_not_read_is_the_refusal_page(): void
    {
        $this->withSession([SessionSignInStore::GRANT => (new TokenGrant('access', 'refresh', time() + 600))->toArray()]);
        $this->api->respond('GET', '/api/v1/tokens/current', 403, A::refusal('permissionMissing', 'You may not do that.'));
        $this->api->respond('GET', '/api/v1/organization', 200, A::organization());

        self::assertPortalPage($this->get('/portal/security')->assertSee('You may not do that.'), 403);
        $this->delete('/portal/security/sessions')->assertRedirect();
        $this->assertSame([], $this->api->callsTo('DELETE', '/api/v1/people/'.$this->personId.'/signInSessions'));
    }

    public function test_the_phones_with_ones_badge_are_listed_with_when_each_was_added_and_last_used_and_revoke(): void
    {
        $this->signInAsMember();
        $this->scriptLists();
        $this->api->respond('GET', '/api/v1/people/'.$this->personId.'/badgeEnrollments', 200, A::list([
            ['id' => A::id('thisPhone'), 'etag' => '"r0329b0ca35aa387f6261f2a5f775274d"', 'name' => 'Safari on iPhone', 'createdAt' => A::MOMENT, 'lastUsedAt' => '2030-01-15T10:00:00Z', 'revokedAt' => null],
            ['id' => A::id('lostPhone'), 'etag' => '"rd64d4d8b089fb2858e3af447da6d921c"', 'name' => 'Chrome on Android', 'createdAt' => A::MOMENT, 'lastUsedAt' => null, 'revokedAt' => '2030-01-15T11:00:00Z'],
        ]));

        $response = $this->get('/portal/security');

        self::assertPortalPage($response);
        $html = (string) $response->getContent();
        $response->assertSeeInOrder(['data-testid="signInSessions"', 'data-testid="badgePhones"', 'Phones with your badge', 'data-testid="personalTokens"'], false);
        $response->assertSeeInOrder(['<tr data-mh-badge-enrollment="'.A::id('thisPhone').'">', '<span class="badge bg-info-lt me-1" data-mh-this-phone="" hidden="">This phone</span>', 'Safari on iPhone', '15 Jan 2030, 09:30 UTC', '15 Jan 2030, 10:00 UTC'], false);
        $this->assertMatchesRegularExpression('#<form method="post" action="http://localhost/portal/security/badge-enrollments/'.A::id('thisPhone').'" data-mh-badge-revoke="'.A::id('thisPhone').'" data-mh-page(="")?>#', $html);
        $response->assertSee('Revoke<span class="visually-hidden"> Safari on iPhone</span>', false);
        $response->assertSeeInOrder(['Chrome on Android', '<td data-label="Last used">Not used yet</td>', 'Revoked 15 Jan 2030, 11:00 UTC'], false);
        $phones = (string) strstr((string) strstr($html, 'data-testid="badgePhones"'), 'data-testid="personalTokens"', true);
        $this->assertStringNotContainsString('Never', $phones, 'A phone not used yet says so.');
        $this->assertStringNotContainsString('badgeEnrollments/'.A::id('lostPhone'), $html, 'A revoked phone offers no Revoke.');
    }

    public function test_with_no_phone_the_list_says_how_to_add_one(): void
    {
        $this->signInAsMember();
        $this->scriptLists();

        $this->get('/portal/security')->assertSee('data-testid="noBadgePhones"', false)->assertSee('No phone has your badge yet. Open the portal on your phone to add it.');
    }

    public function test_revoking_a_phone_says_so(): void
    {
        $this->signInAsMember();
        $this->scriptLists();
        $phone = A::id('lostPhone');
        $path = '/api/v1/people/'.$this->personId.'/badgeEnrollments/'.$phone;
        $this->api->respond('DELETE', $path, 200, ['id' => $phone, 'etag' => '"r477edb97a8cae79447df2c0dd4048fbc"', 'name' => 'Phone', 'createdAt' => A::MOMENT, 'lastUsedAt' => null, 'revokedAt' => A::MOMENT]);

        $this->delete('/portal/security/badge-enrollments/'.$phone)->assertRedirect('http://localhost/portal/security');

        $this->assertCount(1, $this->api->callsTo('DELETE', $path));
        $this->get('/portal/security')->assertSee('Phone revoked');
    }

    public function test_a_refused_revoke_comes_back_in_the_apis_words(): void
    {
        $this->signInAsMember();
        $this->scriptLists();
        $phone = A::id('someoneElses');
        $this->api->respond('DELETE', '/api/v1/people/'.$this->personId.'/badgeEnrollments/'.$phone, 404, A::refusal('notFound', 'There is no such phone.'));

        $this->from('/portal/security')->delete('/portal/security/badge-enrollments/'.$phone)->assertRedirect('http://localhost/portal/security');

        $this->get('/portal/security')->assertSeeInOrder(['data-testid="badgePhones"', 'There is no such phone.', 'data-testid="personalTokens"'], false);
    }

    public function test_signing_out_revokes_the_phones_badge_the_form_names_before_the_sign_in_ends(): void
    {
        $this->signInAsMember();
        $phone = A::id('thisPhone');
        $this->api->respond('DELETE', '/api/v1/people/'.$this->personId.'/badgeEnrollments/'.$phone, 200, ['id' => $phone, 'etag' => '"r477edb97a8cae79447df2c0dd4048fbc"', 'name' => 'Phone', 'createdAt' => A::MOMENT, 'lastUsedAt' => null, 'revokedAt' => A::MOMENT]);
        $this->api->respond('POST', '/api/v1/frontendSignIns/signOuts', 204);
        $this->api->respond('DELETE', '/api/v1/people/'.$this->personId.'/signInSessions/'.$this->signInSessionId, 204);

        $this->post('/sign-out', [BadgeSignOut::FIELD => $phone])->assertRedirect(route('public.home'));

        $paths = array_map(static fn (array $call): string => $call['method'].' '.$call['path'], $this->api->calls);
        $revoked = array_search('DELETE /api/v1/people/'.$this->personId.'/badgeEnrollments/'.$phone, $paths, true);
        $signedOut = array_search('POST /api/v1/frontendSignIns/signOuts', $paths, true);
        $this->assertIsInt($revoked, 'The phone\'s badge is revoked.');
        $this->assertIsInt($signedOut);
        $this->assertLessThan($signedOut, $revoked, 'It is revoked while the person is still signed in.');
        $this->assertNull(session(SessionSignInStore::GRANT));
    }

    public function test_a_sign_out_that_names_no_phone_or_no_id_revokes_nothing(): void
    {
        $this->signInAsMember();
        $this->api->respond('POST', '/api/v1/frontendSignIns/signOuts', 204);
        $this->api->respond('DELETE', '/api/v1/people/'.$this->personId.'/signInSessions/'.$this->signInSessionId, 204);

        $this->post('/sign-out', [BadgeSignOut::FIELD => '../tokens/current'])->assertRedirect(route('public.home'));

        foreach ($this->api->calls as $call) {
            $this->assertStringNotContainsString('badgeEnrollments', $call['path']);
        }
    }

    public function test_ending_this_browsers_session_revokes_the_phones_badge_first_and_every_session_leaves_it_to_the_server(): void
    {
        $this->signInAsMember();
        $phone = A::id('thisPhone');
        $revoke = '/api/v1/people/'.$this->personId.'/badgeEnrollments/'.$phone;
        $this->api->respond('DELETE', $revoke, 200, ['id' => $phone, 'etag' => '"r477edb97a8cae79447df2c0dd4048fbc"', 'name' => 'Phone', 'createdAt' => A::MOMENT, 'lastUsedAt' => null, 'revokedAt' => A::MOMENT]);
        $this->api->respond('DELETE', '/api/v1/people/'.$this->personId.'/signInSessions/'.$this->signInSessionId, 204);

        $this->delete('/portal/security/sessions/'.$this->signInSessionId, [BadgeSignOut::FIELD => $phone])->assertRedirect('http://localhost');

        $this->assertCount(1, $this->api->callsTo('DELETE', $revoke));
        $this->assertSame('DELETE '.$revoke, $this->api->calls[array_key_last($this->api->calls) - 1]['method'].' '.$this->api->calls[array_key_last($this->api->calls) - 1]['path'], 'It is revoked just before the session ends.');

        $this->signInAsMember();
        $this->api->respond('DELETE', '/api/v1/people/'.$this->personId.'/signInSessions', 204);

        $this->delete('/portal/security/sessions', [BadgeSignOut::FIELD => $phone])->assertRedirect('http://localhost');

        $this->assertCount(1, $this->api->callsTo('DELETE', '/api/v1/people/'.$this->personId.'/signInSessions'));
        $this->assertCount(1, $this->api->callsTo('DELETE', $revoke), 'Signing out everywhere asks for no revoke: the server revokes every phone with the sessions.');
    }

    /**
     * Answer the two lists of the security page: this browser and another device, and one token.
     */
    private function scriptLists(): void
    {
        $this->api->respond('GET', '/api/v1/people/'.$this->personId.'/signInSessions', 200, A::list([
            ['id' => $this->signInSessionId, 'etag' => '"rbdab0f50164d81c556488bc55f089136"', 'device' => 'Phone, Sample browser', 'firstSeenAt' => A::MOMENT, 'lastUsedAt' => A::MOMENT, 'current' => true],
            A::signInSession('otherDevice', self::FIREFOX),
        ]));
        $this->api->respond('GET', '/api/v1/people/'.$this->personId.'/personalTokens', 200, A::list([A::personalToken('calendarToken', 'Calendar script')]));
    }

    /**
     * The strip of tabs the sign-in and security pages share, as a page draws it.
     *
     * @param  TestResponse<Response>  $response  The page.
     */
    private static function tabsOf(TestResponse $response): string
    {
        self::assertPortalPage($response);
        if (preg_match('#<nav class="mh-tabs[^"]*"[^>]*data-testid="securityTabs"[^>]*aria-label="Sign-in and security"[^>]*id="tabStrip" data-mh-part\s*>.*?</nav>#s', (string) $response->getContent(), $tabs) !== 1) {
            self::fail('The page draws no strip of tabs.');
        }
        self::assertSame(1, substr_count((string) $response->getContent(), 'data-testid="securityTabs"'), 'The page draws the strip of tabs once.');

        return $tabs[0];
    }

    /**
     * The text of a page from the first mark to the next end after it.
     *
     * @param  string  $html  The page.
     * @param  string  $from  Where it begins.
     * @param  string  $to  What ends it.
     */
    private static function between(string $html, string $from, string $to): string
    {
        $start = strpos($html, $from);
        self::assertIsInt($start, 'The page holds '.$from.'.');
        $end = strpos($html, $to, $start);

        return substr($html, $start, $end === false ? null : $end - $start);
    }
}
