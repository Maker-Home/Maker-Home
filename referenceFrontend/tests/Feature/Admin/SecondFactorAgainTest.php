<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Services\Admin\AdminFeedback;
use App\Services\Admin\FreshProofs;
use Tests\Support\Admin\ContractAnswers as A;

/**
 * A call refused because the role's powers have lapsed (`secondFactorNeeded`, docs/design.md SEC-21,
 * R127, D200): the page or the form is kept and the dialog drawn over the page, which asks the second
 * factor again, or the fresh proof at once where the operation also asks one, so one answer does both.
 * A page is opened again once it is given, at `/confirm`, and a form is sent in the request that gives
 * it. A call still refused so straight after is shown as refused, with the way to sign out and in
 * again, and never asked again. A refusal after a fresh proof goes back to the form's own page with the
 * API's words and what was typed (ADM-2).
 */
final class SecondFactorAgainTest extends AdminScreenTestCase
{
    private const string LAPSED = 'Your role\'s powers have lapsed. Give your second factor again.';

    /** @var array<string, mixed> A role as the form sends it. */
    private const array ROLE = [
        'name' => 'Helpers',
        'levels' => ['members' => 'view', 'money' => 'none', 'events' => 'work', 'certifications' => 'none', 'access' => 'none', 'messages' => 'none', 'reports' => 'view', 'system' => 'none'],
    ];

    public function test_a_form_refused_for_the_second_factor_whose_operation_asks_a_proof_asks_the_proof_at_once_and_one_answer_does_both(): void
    {
        $this->signInHolding(['system.role.view', 'system.globalAdmin']);
        $this->api->answer('POST', '/api/v1/roles', 403, A::refusal('secondFactorNeeded', self::LAPSED));
        $this->api->answer('POST', '/api/v1/roles', 201, A::role('helpers', 'Helpers'));
        $this->api->answer('POST', '/api/v1/frontendProofs', 200, A::begunFreshProof());
        $this->api->answer('POST', '/api/v1/frontendProofs/'.A::id('proof').'/answers', 204, null);

        $this->from('/admin/roles/new')->post('/admin/roles', self::ROLE)->assertRedirect('/admin/roles/new');

        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/frontendProofs/secondFactorAgainSteps'), 'createRole declares a fresh proof, which is asked in place of the second factor.');
        $this->assertSame([['operationId' => 'createRole', 'pathParameters' => []]], array_column($this->api->callsTo('POST', '/api/v1/frontendProofs'), 'body'));
        $state = $this->dialogState();

        $again = $this->from('/admin/roles/new')->post('/admin/roles', [FreshProofs::STATE_FIELD => $state, FreshProofs::WAY_FIELD => 'authenticatorCode', FreshProofs::ANSWER_FIELD => '123456']);

        $again->assertRedirect('/admin/roles/'.A::id('helpers'))->assertSessionHas(AdminFeedback::DONE, 'The role was made.');
        $sent = $this->api->callsTo('POST', '/api/v1/roles');
        $this->assertCount(2, $sent);
        $this->assertEquals($sent[0]['body'], $sent[1]['body'], 'The form is sent again as it was typed.');
    }

    public function test_five_refused_pages_while_powers_are_lapsed_keep_one_page_and_leave_a_waiting_form_in_place(): void
    {
        $this->signInHolding(['system.role.view', 'system.globalAdmin']);
        $this->api->answer('POST', '/api/v1/roles', 403, A::refusal('secondFactorNeeded', self::LAPSED));
        $this->api->answer('POST', '/api/v1/frontendProofs', 200, A::begunFreshProof());
        $this->api->answer('GET', '/api/v1/roles', 403, A::refusal('secondFactorNeeded', self::LAPSED));
        $this->api->answer('POST', '/api/v1/frontendProofs/secondFactorAgainSteps', 200, A::secondFactorAgain());
        $this->from('/admin/roles/new')->post('/admin/roles', self::ROLE);
        $formState = $this->dialogState();

        foreach (range(1, FreshProofs::MOST_WAITING + 1) as $view) {
            $this->get('/admin/roles?cursor=page'.$view)->assertSee('data-testid="secondFactorAgain"', false)->assertSee('href="#confirmDialog"', false)
                ->assertSee('data-testid="confirmDialog"', false);
        }

        $waiting = session(FreshProofs::SESSION_KEY);
        $this->assertIsArray($waiting);
        $this->assertArrayHasKey($formState, $waiting, 'The form typed and left for the dialog still waits.');
        $this->assertCount(2, $waiting, 'One page waits beside the form, the newest.');
        $this->assertSame('cursor=page'.(FreshProofs::MOST_WAITING + 1), http_build_query(array_values(array_filter($waiting, static fn (mixed $entry): bool => is_array($entry) && $entry['method'] === 'GET'))[0]['input']));
    }

    public function test_a_form_still_refused_for_the_second_factor_after_the_answer_is_shown_refused_and_not_asked_again(): void
    {
        $this->signInHolding(['system.role.view', 'system.globalAdmin']);
        $this->api->answer('POST', '/api/v1/roles', 403, A::refusal('secondFactorNeeded', self::LAPSED));
        $this->api->answer('POST', '/api/v1/frontendProofs', 200, A::begunFreshProof());
        $this->api->answer('POST', '/api/v1/frontendProofs/'.A::id('proof').'/answers', 204, null);
        $this->api->answer('GET', '/api/v1/permissions', 200, A::list(A::catalogue()));
        $this->from('/admin/roles/new')->post('/admin/roles', self::ROLE);

        $again = $this->from('/admin/roles/new')->post('/admin/roles', [FreshProofs::STATE_FIELD => $this->dialogState(), FreshProofs::WAY_FIELD => 'authenticatorCode', FreshProofs::ANSWER_FIELD => '123456']);

        $again->assertRedirect('/admin/roles/new');
        $this->assertEmpty(session(FreshProofs::SESSION_KEY), 'Nothing is kept to ask again.');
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
        $this->api->answer('GET', '/api/v1/roles', 403, A::refusal('secondFactorNeeded', self::LAPSED));
        $this->api->answer('GET', '/api/v1/roles', 200, A::list([A::role('helpers', 'Helpers')]));
        $this->api->answer('POST', '/api/v1/frontendProofs/secondFactorAgainSteps', 200, A::secondFactorAgain());
        $this->api->answer('POST', '/api/v1/frontendProofs/secondFactorAgainAnswers', 204, null);

        $refused = $this->get('/admin/roles?cursor=secondPage');

        self::assertAdminPage($refused, 403);
        $refused->assertSee(self::LAPSED)->assertSee('data-testid="secondFactorAgain"', false)->assertSee('Sign-in and security')
            ->assertSee('data-testid="confirmDialog"', false)->assertSee('Give your second factor')
            ->assertSee('action="/confirm"', false)->assertSee('With a code from your authenticator app')->assertDontSee('Email me a link');
        $this->assertSame(1, preg_match('/name="'.FreshProofs::STATE_FIELD.'" value="([A-Za-z0-9_-]+)"/', (string) $refused->getContent(), $found));

        $this->post('/confirm', [FreshProofs::STATE_FIELD => $found[1] ?? '', FreshProofs::WAY_FIELD => 'authenticatorCode', FreshProofs::ANSWER_FIELD => '123456'])
            ->assertRedirect('/admin/roles?cursor=secondPage');

        $this->assertSame([['way' => 'authenticatorCode', 'answer' => '123456']], array_column($this->api->callsTo('POST', '/api/v1/frontendProofs/secondFactorAgainAnswers'), 'body'));
        $this->get('/admin/roles?cursor=secondPage')->assertOk()->assertSee('Helpers')->assertDontSee('data-testid="confirmDialog"', false);
    }

    public function test_a_page_still_refused_straight_after_the_dialog_offers_signing_in_again_and_not_another_dialog(): void
    {
        $this->signInHolding(['system.role.view']);
        $this->api->answer('GET', '/api/v1/roles', 403, A::refusal('secondFactorNeeded', self::LAPSED));
        $this->api->answer('POST', '/api/v1/frontendProofs/secondFactorAgainSteps', 200, A::secondFactorAgain());
        $this->api->answer('POST', '/api/v1/frontendProofs/secondFactorAgainAnswers', 204, null);
        $refused = $this->get('/admin/roles');
        preg_match('/name="'.FreshProofs::STATE_FIELD.'" value="([A-Za-z0-9_-]+)"/', (string) $refused->getContent(), $found);
        $this->post('/confirm', [FreshProofs::STATE_FIELD => $found[1] ?? '', FreshProofs::WAY_FIELD => 'authenticatorCode', FreshProofs::ANSWER_FIELD => '123456'])->assertRedirect('/admin/roles');

        $again = $this->get('/admin/roles');

        self::assertAdminPage($again, 403);
        $again->assertSee('Sign out and sign in again')->assertDontSee('data-testid="secondFactorAgain"', false)->assertDontSee('data-testid="confirmDialog"', false);
        $this->assertEmpty(session(FreshProofs::SESSION_KEY));
        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/frontendProofs/secondFactorAgainSteps'));
    }

    public function test_a_role_holder_with_no_second_factor_is_led_to_set_one_up(): void
    {
        $this->signInHolding(['system.role.view']);
        $this->api->answer('GET', '/api/v1/roles', 403, A::refusal('secondFactorNeeded', self::LAPSED));
        $this->api->answer('POST', '/api/v1/frontendProofs/secondFactorAgainSteps', 200, A::secondFactorAgain('setUpDue'));

        $page = $this->get('/admin/roles');

        $page->assertSee('data-testid="setUpDue"', false)->assertSee('href="/portal/security/secondFactors"', false)
            ->assertDontSee('name="answer"', false);
        self::assertAdminPage($page, 403);
    }

    public function test_a_role_holder_with_no_second_factor_refused_on_a_form_whose_operation_asks_a_proof_is_led_to_set_one_up_and_nothing_is_kept(): void
    {
        $this->signInHolding(['system.role.view', 'system.globalAdmin']);
        $this->api->answer('POST', '/api/v1/roles', 403, A::refusal('secondFactorNeeded', self::LAPSED));
        $this->api->answer('POST', '/api/v1/frontendProofs', 200, A::begunFreshProof(['password']));
        $this->api->answer('POST', '/api/v1/frontendProofs/secondFactorAgainSteps', 200, A::secondFactorAgain('setUpDue'));
        $this->api->answer('GET', '/api/v1/permissions', 200, A::list(A::catalogue()));

        $this->from('/admin/roles/new')->post('/admin/roles', self::ROLE)->assertRedirect('/admin/roles/new');

        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/frontendProofs/secondFactorAgainSteps'), 'The proof offers no second factor, so the API is asked whether one is due.');
        $this->assertEmpty(session(FreshProofs::SESSION_KEY), 'Nothing is kept: a password would bring no powers back.');
        $page = $this->get('/admin/roles/new');
        $page->assertSee('data-testid="setUpDue"', false)->assertSee('href="/portal/security/secondFactors"', false)->assertDontSee('name="answer"', false);
        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/roles'), 'Nothing was sent again.');
    }

    public function test_a_wrong_answer_on_a_page_draws_it_again_with_the_dialog_and_the_servers_words(): void
    {
        $this->signInHolding(['system.role.view']);
        $this->api->answer('GET', '/api/v1/roles', 403, A::refusal('secondFactorNeeded', self::LAPSED));
        $this->api->answer('POST', '/api/v1/frontendProofs/secondFactorAgainSteps', 200, A::secondFactorAgain());
        $this->api->answer('POST', '/api/v1/frontendProofs/secondFactorAgainAnswers', 400, A::refusal('malformed', 'That did not work.', ['answer' => 'That code is not the one your app shows now.']));
        $refused = $this->get('/admin/roles');
        preg_match('/name="'.FreshProofs::STATE_FIELD.'" value="([A-Za-z0-9_-]+)"/', (string) $refused->getContent(), $found);

        $this->post('/confirm', [FreshProofs::STATE_FIELD => $found[1] ?? '', FreshProofs::WAY_FIELD => 'authenticatorCode', FreshProofs::ANSWER_FIELD => '000000'])->assertRedirect('/admin/roles');

        $page = $this->get('/admin/roles');
        $page->assertSee('data-testid="confirmError"', false)->assertSee('That code is not the one your app shows now.')->assertSee('value="'.($found[1] ?? '').'"', false);
        $this->assertCount(2, $this->api->callsTo('POST', '/api/v1/frontendProofs/secondFactorAgainSteps'), 'Begun again for fresh options, and not a third time when the page is drawn.');
    }

    public function test_a_refusal_after_a_fresh_proof_goes_back_to_the_forms_own_page_with_the_apis_words_and_what_was_typed(): void
    {
        $this->signInHolding(['system.role.view', 'system.globalAdmin']);
        $this->api->answer('GET', '/api/v1/permissions', 200, A::list(A::catalogue()));

        $again = $this->sendThroughFreshProof('POST', '/api/v1/roles', 400, A::refusal('malformed', 'Another role already has this name.', ['name' => 'Another role already has this name.']), '/admin/roles/new', 'POST', '/admin/roles', self::ROLE, 'createRole', []);

        $again->assertRedirect('/admin/roles/new');
        $page = $this->get('/admin/roles/new');
        self::assertAdminPage($page);
        $page->assertSee('data-code="malformed"', false)->assertSee('Another role already has this name.')->assertSee('value="Helpers"', false);
        $page->assertDontSee('data-testid="confirmDialog"', false);
        $this->assertMatchesRegularExpression('/<input[^>]*class="[^"]*is-invalid[^"]*"[^>]*id="roleName"/', (string) $page->getContent());
    }

    /**
     * The state of the dialog kept for the next page.
     */
    private function dialogState(): string
    {
        $dialog = session(FreshProofs::DIALOG_KEY);
        $this->assertIsArray($dialog, 'A dialog is kept for the page.');
        $this->assertIsString($dialog['state']);

        return $dialog['state'];
    }
}
