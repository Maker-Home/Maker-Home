<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Services\Admin\AdminFeedback;
use App\Services\Admin\Reauthentications;
use Tests\Support\Admin\ContractAnswers as A;

/**
 * A call refused because the role's powers have lapsed (`secondFactorNeeded`, docs/design.md SEC-21,
 * R127, D200): the page or the form is kept and the dialog drawn over the page, which asks the second
 * factor again, or the reauthentication at once where the operation also asks one, so one answer does both.
 * A page is opened again once it is given, at `/confirm`, and a form is sent in the request that gives
 * it. A call still refused so straight after is shown as refused, with the way to sign out and in
 * again, and never asked again. A refusal after a reauthentication goes back to the form's own page with the
 * API's words and what was typed (ADM-2).
 */
final class SecondFactorAgainTest extends AdminScreenTestCase
{
    private const string LAPSED = 'Your role\'s powers have lapsed. Give your second factor again.';

    /** @var array<string, mixed> A role as the form sends it. */
    private const array ROLE = [
        'name' => 'Helpers',
        'permissions' => ['members.person.view', 'events.session.edit'],
    ];

    public function test_a_form_refused_for_the_second_factor_whose_operation_asks_a_reauthentication_asks_the_reauthentication_at_once_and_one_answer_does_both(): void
    {
        $this->signInHolding(['system.role.view', 'system.globalAdmin']);
        $this->api->respond('POST', '/api/v1/roles', 403, A::refusal('secondFactorNeeded', self::LAPSED));
        $this->api->respond('POST', '/api/v1/roles', 201, A::role('helpers', 'Helpers'));
        $this->api->respond('POST', '/api/v1/frontendReauthentications', 200, A::begunReauthentication());
        $this->api->respond('POST', '/api/v1/frontendReauthentications/'.A::id('reauthentication').'/answers', 204, null);

        $this->from('/admin/roles/new')->post('/admin/roles', self::ROLE)->assertRedirect('/admin/roles/new');

        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/frontendReauthentications/secondFactorAgainSteps'), 'createRole declares a reauthentication, which is asked in place of the second factor.');
        $this->assertSame([['operationId' => 'createRole', 'pathParameters' => []]], array_column($this->api->callsTo('POST', '/api/v1/frontendReauthentications'), 'body'));
        $state = $this->dialogState();

        $again = $this->from('/admin/roles/new')->post('/admin/roles', [Reauthentications::STATE_FIELD => $state, Reauthentications::WAY_FIELD => 'authenticatorCode', Reauthentications::ANSWER_FIELD => '123456']);

        $again->assertRedirect('/admin/roles/'.A::id('helpers'))->assertSessionMissing(AdminFeedback::DONE);
        $sent = $this->api->callsTo('POST', '/api/v1/roles');
        $this->assertCount(2, $sent);
        $this->assertEquals($sent[0]['body'], $sent[1]['body'], 'The form is sent again as it was typed.');
    }

    public function test_while_the_server_asks_no_reauthentication_a_form_whose_operation_declares_one_is_sent_without_the_dialog(): void
    {
        config([Reauthentications::ASK_KEY => false]);
        $this->signInHolding(['system.role.view', 'system.globalAdmin']);
        $this->api->respond('POST', '/api/v1/roles', 403, A::refusal('secondFactorNeeded', self::LAPSED));
        $this->api->respond('POST', '/api/v1/roles', 201, A::role('helpers', 'Helpers'));
        $this->api->respond('POST', '/api/v1/frontendReauthentications/secondFactorAgainSteps', 200, A::secondFactorAgain());
        $this->api->respond('POST', '/api/v1/frontendReauthentications/secondFactorAgainAnswers', 204, null);

        $this->from('/admin/roles/new')->post('/admin/roles', self::ROLE)->assertRedirect('/admin/roles/new');
        $again = $this->from('/admin/roles/new')->post('/admin/roles', [Reauthentications::STATE_FIELD => $this->dialogState(), Reauthentications::WAY_FIELD => 'authenticatorCode', Reauthentications::ANSWER_FIELD => '123456']);

        $again->assertRedirect('/admin/roles/'.A::id('helpers'))->assertSessionMissing(AdminFeedback::DONE);
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/frontendReauthentications'), 'createRole declares a reauthentication, and none is asked.');
        $this->assertCount(2, $this->api->callsTo('POST', '/api/v1/roles'));
    }

    public function test_five_refused_pages_while_powers_are_lapsed_keep_one_page_and_leave_a_waiting_form_in_place(): void
    {
        $this->signInHolding(['system.role.view', 'system.globalAdmin']);
        $this->api->respond('POST', '/api/v1/roles', 403, A::refusal('secondFactorNeeded', self::LAPSED));
        $this->api->respond('POST', '/api/v1/frontendReauthentications', 200, A::begunReauthentication());
        $this->api->respond('GET', '/api/v1/roles', 403, A::refusal('secondFactorNeeded', self::LAPSED));
        $this->api->respond('POST', '/api/v1/frontendReauthentications/secondFactorAgainSteps', 200, A::secondFactorAgain());
        $this->from('/admin/roles/new')->post('/admin/roles', self::ROLE);
        $formState = $this->dialogState();

        foreach (range(1, Reauthentications::MOST_WAITING + 1) as $view) {
            $this->get('/admin/roles?cursor=page'.$view)->assertSee('data-testid="secondFactorAgain"', false)->assertSee('href="#confirmDialog"', false)
                ->assertSee('data-testid="confirmDialog"', false);
        }

        $waiting = session(Reauthentications::SESSION_KEY);
        $this->assertIsArray($waiting);
        $this->assertArrayHasKey($formState, $waiting, 'The form typed and left for the dialog still waits.');
        $this->assertCount(2, $waiting, 'One page waits beside the form, the newest.');
        $this->assertSame('cursor=page'.(Reauthentications::MOST_WAITING + 1), http_build_query(array_values(array_filter($waiting, static fn (mixed $entry): bool => is_array($entry) && $entry['method'] === 'GET'))[0]['input']));
    }

    public function test_a_form_still_refused_for_the_second_factor_after_the_answer_is_shown_refused_and_not_asked_again(): void
    {
        $this->signInHolding(['system.role.view', 'system.globalAdmin']);
        $this->api->respond('POST', '/api/v1/roles', 403, A::refusal('secondFactorNeeded', self::LAPSED));
        $this->api->respond('POST', '/api/v1/frontendReauthentications', 200, A::begunReauthentication());
        $this->api->respond('POST', '/api/v1/frontendReauthentications/'.A::id('reauthentication').'/answers', 204, null);
        $this->api->fallback('GET', '/api/v1/permissions', 200, A::list(A::catalogue()));
        $this->api->fallback('GET', '/api/v1/roles', 200, A::list([]));
        $this->from('/admin/roles/new')->post('/admin/roles', self::ROLE);

        $again = $this->from('/admin/roles/new')->post('/admin/roles', [Reauthentications::STATE_FIELD => $this->dialogState(), Reauthentications::WAY_FIELD => 'authenticatorCode', Reauthentications::ANSWER_FIELD => '123456']);

        $again->assertRedirect('/admin/roles/new');
        $this->assertEmpty(session(Reauthentications::SESSION_KEY), 'Nothing is kept to ask again.');
        $page = $this->get('/admin/roles/new');
        self::assertAdminPage($page);
        $page->assertSee(self::LAPSED)->assertSee('data-code="secondFactorNeeded"', false)->assertSee('Sign out and sign in again');
        $page->assertDontSee('data-testid="secondFactorAgain"', false)->assertDontSee('data-testid="confirmDialog"', false);
        $page->assertSee('value="Helpers"', false);
        $this->assertCount(2, $this->api->callsTo('POST', '/api/v1/roles'));
    }

    public function test_a_page_refused_for_the_second_factor_draws_the_dialog_over_it_and_is_opened_again_once_it_is_given(): void
    {
        $this->signInHolding(['system.role.view']);
        $this->api->respond('GET', '/api/v1/roles', 403, A::refusal('secondFactorNeeded', self::LAPSED));
        $this->api->respond('GET', '/api/v1/roles', 200, A::list([A::role('helpers', 'Helpers')]));
        $this->api->fallback('GET', '/api/v1/permissions', 200, A::list(A::catalogue()));
        $this->api->respond('POST', '/api/v1/frontendReauthentications/secondFactorAgainSteps', 200, A::secondFactorAgain());
        $this->api->respond('POST', '/api/v1/frontendReauthentications/secondFactorAgainAnswers', 204, null);

        $refused = $this->get('/admin/roles?cursor=secondPage');

        self::assertAdminPage($refused, 403);
        $refused->assertSee(self::LAPSED)->assertSee('data-testid="secondFactorAgain"', false)->assertSee('Sign-in and security')
            ->assertSee('data-testid="confirmDialog"', false)->assertSee('Enter the code from your authenticator app')->assertDontSee('second factor</h2>', false)
            ->assertSee('action="/confirm"', false)->assertSee('With a code from your authenticator app')->assertDontSee('Email me a link');
        $this->assertSame(1, preg_match('/name="'.Reauthentications::STATE_FIELD.'" value="([A-Za-z0-9_-]+)"/', (string) $refused->getContent(), $found));

        $this->post('/confirm', [Reauthentications::STATE_FIELD => $found[1] ?? '', Reauthentications::WAY_FIELD => 'authenticatorCode', Reauthentications::ANSWER_FIELD => '123456'])
            ->assertRedirect('/admin/roles?cursor=secondPage');

        $this->assertSame([['way' => 'authenticatorCode', 'answer' => '123456']], array_column($this->api->callsTo('POST', '/api/v1/frontendReauthentications/secondFactorAgainAnswers'), 'body'));
        $this->get('/admin/roles?cursor=secondPage')->assertOk()->assertSee('Helpers')->assertDontSee('data-testid="confirmDialog"', false);
    }

    public function test_a_page_still_refused_straight_after_the_dialog_offers_signing_in_again_and_not_another_dialog(): void
    {
        $this->signInHolding(['system.role.view']);
        $this->api->respond('GET', '/api/v1/roles', 403, A::refusal('secondFactorNeeded', self::LAPSED));
        $this->api->respond('POST', '/api/v1/frontendReauthentications/secondFactorAgainSteps', 200, A::secondFactorAgain());
        $this->api->respond('POST', '/api/v1/frontendReauthentications/secondFactorAgainAnswers', 204, null);
        $refused = $this->get('/admin/roles');
        preg_match('/name="'.Reauthentications::STATE_FIELD.'" value="([A-Za-z0-9_-]+)"/', (string) $refused->getContent(), $found);
        $this->post('/confirm', [Reauthentications::STATE_FIELD => $found[1] ?? '', Reauthentications::WAY_FIELD => 'authenticatorCode', Reauthentications::ANSWER_FIELD => '123456'])->assertRedirect('/admin/roles');

        $again = $this->get('/admin/roles');

        self::assertAdminPage($again, 403);
        $again->assertSee('Sign out and sign in again')->assertDontSee('data-testid="secondFactorAgain"', false)->assertDontSee('data-testid="confirmDialog"', false);
        $this->assertEmpty(session(Reauthentications::SESSION_KEY));
        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/frontendReauthentications/secondFactorAgainSteps'));
    }

    public function test_a_role_holder_with_no_second_factor_is_led_to_set_one_up(): void
    {
        $this->signInHolding(['system.role.view']);
        $this->api->respond('GET', '/api/v1/roles', 403, A::refusal('secondFactorNeeded', self::LAPSED));
        $this->api->respond('POST', '/api/v1/frontendReauthentications/secondFactorAgainSteps', 200, A::secondFactorAgain('setUpDue'));

        $page = $this->get('/admin/roles');

        $page->assertSee('data-testid="setUpDue"', false)->assertSee('href="/portal/security/sign-in"', false)
            ->assertDontSee('name="answer"', false);
        $page->assertSee('Your role asks for a second factor')->assertDontSee('attendance');
        self::assertAdminPage($page, 403);
    }

    public function test_a_person_who_teaches_a_class_and_holds_no_role_is_led_to_set_one_up_in_words_that_name_no_role(): void
    {
        $this->signInHolding([]);
        $this->api->respond('GET', '/api/v1/roles', 403, A::refusal('secondFactorNeeded', self::LAPSED));
        $this->api->respond('POST', '/api/v1/frontendReauthentications/secondFactorAgainSteps', 200, A::secondFactorAgain('setUpDue'));

        $page = $this->get('/admin/roles');

        $page->assertSee('data-testid="setUpDue"', false)->assertSee('You need a second factor to take attendance for a class you teach')
            ->assertDontSee('Your role asks')->assertSee('href="/portal/security/sign-in"', false);
    }

    public function test_a_role_holder_with_no_second_factor_refused_on_a_form_whose_operation_asks_a_reauthentication_is_led_to_set_one_up_and_nothing_is_kept(): void
    {
        $this->signInHolding(['system.role.view', 'system.globalAdmin']);
        $this->api->respond('POST', '/api/v1/roles', 403, A::refusal('secondFactorNeeded', self::LAPSED));
        $this->api->respond('POST', '/api/v1/frontendReauthentications', 200, A::begunReauthentication(['password']));
        $this->api->respond('POST', '/api/v1/frontendReauthentications/secondFactorAgainSteps', 200, A::secondFactorAgain('setUpDue'));
        $this->api->fallback('GET', '/api/v1/permissions', 200, A::list(A::catalogue()));
        $this->api->fallback('GET', '/api/v1/roles', 200, A::list([]));

        $this->from('/admin/roles/new')->post('/admin/roles', self::ROLE)->assertRedirect('/admin/roles/new');

        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/frontendReauthentications/secondFactorAgainSteps'), 'The reauthentication offers no second factor, so the API is asked whether one is due.');
        $this->assertEmpty(session(Reauthentications::SESSION_KEY), 'Nothing is kept: a password would bring no powers back.');
        $page = $this->get('/admin/roles/new');
        $page->assertSee('data-testid="setUpDue"', false)->assertSee('href="/portal/security/sign-in"', false)->assertDontSee('name="answer"', false);
        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/roles'), 'Nothing was sent again.');
    }

    public function test_a_wrong_answer_on_a_page_draws_it_again_with_the_dialog_and_the_servers_words(): void
    {
        $this->signInHolding(['system.role.view']);
        $this->api->respond('GET', '/api/v1/roles', 403, A::refusal('secondFactorNeeded', self::LAPSED));
        $this->api->respond('POST', '/api/v1/frontendReauthentications/secondFactorAgainSteps', 200, A::secondFactorAgain());
        $this->api->respond('POST', '/api/v1/frontendReauthentications/secondFactorAgainAnswers', 400, A::refusal('invalidArgument', 'That did not work.', ['answer' => 'That code is not the one your app shows now.']));
        $refused = $this->get('/admin/roles');
        preg_match('/name="'.Reauthentications::STATE_FIELD.'" value="([A-Za-z0-9_-]+)"/', (string) $refused->getContent(), $found);

        $this->post('/confirm', [Reauthentications::STATE_FIELD => $found[1] ?? '', Reauthentications::WAY_FIELD => 'authenticatorCode', Reauthentications::ANSWER_FIELD => '000000'])->assertRedirect('/admin/roles');

        $page = $this->get('/admin/roles');
        $page->assertSee('data-testid="confirmError"', false)->assertSee('That code is not the one your app shows now.')->assertSee('value="'.($found[1] ?? '').'"', false);
        $this->assertCount(2, $this->api->callsTo('POST', '/api/v1/frontendReauthentications/secondFactorAgainSteps'), 'Begun again for fresh options, and not a third time when the page is drawn.');
    }

    public function test_a_refusal_after_a_reauthentication_goes_back_to_the_forms_own_page_with_the_apis_words_and_what_was_typed(): void
    {
        $this->signInHolding(['system.role.view', 'system.globalAdmin']);
        $this->api->fallback('GET', '/api/v1/permissions', 200, A::list(A::catalogue()));
        $this->api->fallback('GET', '/api/v1/roles', 200, A::list([]));

        $again = $this->sendThroughReauthentication('POST', '/api/v1/roles', 400, A::refusal('invalidArgument', 'Another role already has this name.', ['name' => 'Another role already has this name.']), '/admin/roles/new', 'POST', '/admin/roles', self::ROLE, 'createRole', []);

        $again->assertRedirect('/admin/roles/new');
        $page = $this->get('/admin/roles/new');
        self::assertAdminPage($page);
        $page->assertSee('data-code="invalidArgument"', false)->assertSee('Another role already has this name.')->assertSee('value="Helpers"', false);
        $page->assertDontSee('data-testid="confirmDialog"', false);
        $this->assertMatchesRegularExpression('/<input[^>]*class="[^"]*is-invalid[^"]*"[^>]*id="roleName"/', (string) $page->getContent());
    }

    /**
     * The state of the dialog kept for the next page.
     */
    private function dialogState(): string
    {
        $dialog = session(Reauthentications::DIALOG_KEY);
        $this->assertIsArray($dialog, 'A dialog is kept for the page.');
        $this->assertIsString($dialog['state']);

        return $dialog['state'];
    }
}
