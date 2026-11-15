<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\ConfirmLink\RequestProofLink;
use App\Services\Admin\FreshProofs;
use App\Services\ConfirmLink\ProofLinks;
use App\Support\ConfirmLink\LandingOutcome;
use App\Support\ConfirmLink\LinkLanding;
use Psr\Log\LoggerInterface;
use Tests\Support\Admin\ContractAnswers;
use Tests\Support\MemoryLogger;

/**
 * An action the API says needs a fresh proof (docs/design.md SEC-59, SEC-19, D200): the browser goes
 * back to the page the form came from with the one dialog over it, which says in the server's words what
 * is about to be done, and one answer gives the proof and sends the form, with no further press.
 */
final class FreshProofTest extends AdminTestCase
{
    private const string SUSPENSION = '/api/v1/people/'.self::OTHER.'/suspension';

    private const string PAGE = '/admin/people/'.self::OTHER;

    private const string ACTION = '/admin/people/'.self::OTHER.'/suspension';

    private const string PROOF = 'ProofProofProofProof01';

    private const string ANSWERS = '/api/v1/frontendProofs/'.self::PROOF.'/answers';

    private const string WORDS = 'Suspend Other Person, who will not be able to sign in or open a door.';

    public function test_a_suspension_that_needs_a_proof_draws_the_dialog_over_the_page_and_one_answer_sends_it(): void
    {
        $this->asksAProof();
        $this->api->answer('PUT', self::SUSPENSION, 200, self::person(self::OTHER, ['suspended' => true]));
        $this->api->answer('POST', self::ANSWERS, 204);

        $this->from(self::PAGE)->post(self::ACTION, ['reason' => 'Left the door propped open.'])->assertRedirect(self::PAGE);

        $this->assertSame([['operationId' => 'suspendPerson', 'pathParameters' => ['personId' => self::OTHER]]], array_column($this->api->callsTo('POST', '/api/v1/frontendProofs'), 'body'));
        $page = $this->get(self::PAGE)->assertOk();
        $page->assertSee('data-testid="confirmDialog"', false)->assertSee('<p data-testid="proof-action">'.self::WORDS.'</p>', false)
            ->assertSee('With a code from your authenticator app')->assertSee('With a recovery code')
            ->assertDontSee('With your password')->assertDontSee('Email me a link')->assertDontSee('data-mh-passkey=', false)
            ->assertSee('action="'.self::ACTION.'"', false)->assertDontSee('name="_method"', false)
            ->assertSee('/assets/confirm.js?v=', false)->assertDontSee('/assets/passkey.js', false)
            ->assertSee('href="http://localhost/confirm/cancel?state=', false);
        $page->assertDontSee('Left the door propped open.');
        self::assertEveryFormCarriesTheToken($page);
        self::assertNothingInline($page);
        $state = $this->stateDrawnIn((string) $page->getContent());
        $this->get(self::PAGE)->assertOk()->assertSee('data-testid="confirmDialog"', false)->assertSee('value="'.$state.'"', false);
        $this->api->always('GET', '/api/v1/eventCategories', 200, ContractAnswers::list([]));
        $this->api->always('GET', '/api/v1/events', 200, ContractAnswers::list([]));
        $this->get('/events')->assertOk()->assertDontSee('data-testid="confirmDialog"', false);
        // A reload or Back draws it again while the form waits.
        $this->get(self::PAGE)->assertOk()->assertSee('data-testid="confirmDialog"', false);

        $this->from(self::PAGE)->post(self::ACTION, $this->answer($state, '123456'))->assertSessionHas('admin.done');

        $this->assertSame([['way' => 'authenticatorCode', 'answer' => '123456']], array_column($this->api->callsTo('POST', self::ANSWERS), 'body'));
        $sent = $this->api->callsTo('PUT', self::SUSPENSION);
        $this->assertCount(2, $sent);
        $this->assertSame(['reason' => 'Left the door propped open.'], $sent[1]['body'], 'The form is sent as it was typed, on the one press.');
        $this->assertSame([], session(FreshProofs::SESSION_KEY), 'Nothing waits once it is sent.');

        $this->post(self::ACTION, $this->answer($state, '123456'))->assertStatus(409)
            ->assertSee('data-testid="alreadySent"', false)->assertSee('cannot be shown again');
        $this->assertCount(2, $this->api->callsTo('PUT', self::SUSPENSION), 'A second press sends nothing.');
        $this->assertCount(1, $this->api->callsTo('POST', self::ANSWERS), 'A second press calls nothing.');
        $this->get(self::PAGE)->assertOk()->assertDontSee('data-testid="confirmDialog"', false);
    }

    public function test_a_second_press_that_waited_behind_the_first_on_the_session_before_the_proof_is_told_it_was_sent_and_keeps_the_browsers_new_session(): void
    {
        $this->asksAProof();
        $this->api->answer('PUT', self::SUSPENSION, 200, self::person(self::OTHER, ['suspended' => true]));
        $this->api->answer('POST', self::ANSWERS, 204);
        $this->from(self::PAGE)->post(self::ACTION, ['reason' => 'Left the door propped open.']);
        $state = $this->drawnState();
        $store = $this->app->make('session.store');
        $before = $store->getId();

        $this->withCookie('__Host-mhSession', $before)->from(self::PAGE)->post(self::ACTION, $this->answer($state, '123456'))->assertSessionHas('admin.done');
        $this->assertNotSame($before, $store->getId());
        $store->flush();

        $queued = $this->withCookie('__Host-mhSession', $before)->post(self::ACTION, $this->answer($state, '123456'));

        $queued->assertStatus(409)->assertSee('data-testid="alreadySent"', false);
        $queued->assertCookieMissing('__Host-mhSession');
        $this->assertCount(2, $this->api->callsTo('PUT', self::SUSPENSION), 'The press that waited sends nothing.');
        $this->assertCount(1, $this->api->callsTo('POST', self::ANSWERS), 'And calls nothing.');
    }

    public function test_the_confirm_press_cannot_change_the_kept_form_or_add_to_it(): void
    {
        $this->asksAProof();
        $this->api->answer('POST', self::ANSWERS, 204);
        $this->api->answer('PUT', self::SUSPENSION, 200, self::person(self::OTHER, ['suspended' => true]));
        $this->from(self::PAGE)->post(self::ACTION, ['reason' => 'Left the door propped open.']);

        $this->from(self::PAGE)->post(self::ACTION, ['reason' => 'Another reason typed with the answer.', 'extra' => 'A field the form never had.'] + $this->answer($this->drawnState(), '123456'))->assertSessionHas('admin.done');

        $this->assertSame(['reason' => 'Left the door propped open.'], $this->api->callsTo('PUT', self::SUSPENSION)[1]['body'], 'The API receives exactly the fields first typed.');
    }

    public function test_a_wrong_answer_draws_the_dialog_again_in_the_servers_words_and_the_form_still_waits(): void
    {
        $this->asksAProof();
        $this->api->answer('POST', self::ANSWERS, 400, self::refusal('malformed', 'That did not work.', ['answer' => 'That code is not the one your app shows now.']));
        $this->api->answer('POST', self::ANSWERS, 204);
        $this->api->answer('PUT', self::SUSPENSION, 200, self::person(self::OTHER, ['suspended' => true]));
        $this->from(self::PAGE)->post(self::ACTION, ['reason' => 'Left the door propped open.']);
        $state = $this->drawnState();

        $this->from(self::PAGE)->post(self::ACTION, $this->answer($state, '999111'))->assertRedirect(self::PAGE);

        $page = $this->get(self::PAGE)->assertOk();
        $page->assertSee('data-testid="confirmError"', false)->assertSee('That code is not the one your app shows now.')
            ->assertSee('value="'.$state.'"', false)->assertDontSee('999111');
        $this->assertCount(2, $this->api->callsTo('POST', '/api/v1/frontendProofs'), 'The proof is begun again for fresh options.');
        $this->assertCount(1, $this->api->callsTo('PUT', self::SUSPENSION), 'Nothing was sent.');
        $this->assertStringNotContainsString('999111', serialize($this->app['session.store']->all()));

        $this->from(self::PAGE)->post(self::ACTION, $this->answer($state, '123456'))->assertSessionHas('admin.done');
        $this->assertCount(2, $this->api->callsTo('PUT', self::SUSPENSION));
    }

    public function test_the_answer_is_never_kept_logged_or_drawn_and_the_session_entry_from_before_the_proof_is_destroyed(): void
    {
        $log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $log);
        $this->asksAProof();
        $this->api->answer('POST', self::ANSWERS, 400, self::refusal('malformed', 'That did not work.', ['answer' => 'That code is not right.']));
        $this->api->answer('POST', self::ANSWERS, 204);
        $this->api->answer('PUT', self::SUSPENSION, 200, self::person(self::OTHER, ['suspended' => true]));
        $this->from(self::PAGE)->post(self::ACTION, ['reason' => 'Left the door propped open.']);
        $state = $this->drawnState();
        $this->from(self::PAGE)->post(self::ACTION, $this->answer($state, 'WrongCode4242'));
        $store = $this->app->make('session.store');
        $before = $store->getId();
        $handler = $store->getHandler();

        $this->assertNotSame('', $handler->read($before));

        $this->withCookie('__Host-mhSession', $before)->from(self::PAGE)->post(self::ACTION, $this->answer($state, 'RightCode5151'))->assertSessionHas('admin.done');

        $this->assertNotSame($before, $this->app->make('session.store')->getId(), 'The session id is replaced at the proof.');
        $left = $this->app->make('session.store')->getEncrypter()->decrypt((string) $handler->read($before));
        $this->assertIsString($left);
        $left = unserialize($left);
        $this->assertIsArray($left);
        $this->assertSame(['_flash', '_token', 'freshProofs'], self::sortedKeys($left), 'The entry under the old id holds nothing but the mark that the press was sent.');
        $this->assertIsArray($left['freshProofs']);
        $this->assertSame(['leftBehind', 'sent'], self::sortedKeys($left['freshProofs']));
        $kept = serialize($this->app['session.store']->all()).json_encode($log->entries());
        foreach (['WrongCode4242', 'RightCode5151'] as $answer) {
            $this->assertStringNotContainsString($answer, $kept, 'An answer is in neither the session nor the log.');
        }
        $this->assertSame(['reason' => 'Left the door propped open.'], $this->api->callsTo('PUT', self::SUSPENSION)[1]['body'], 'No field of the answer reaches the screen.');
    }

    public function test_a_suspension_refused_after_the_proof_goes_back_to_the_persons_page_with_the_apis_words_and_the_reason_typed(): void
    {
        $this->asksAProof();
        $this->api->answer('POST', self::ANSWERS, 204);
        $this->api->answer('PUT', self::SUSPENSION, 409, self::refusal('alreadySuspended', 'This person is already suspended.'));
        $this->from(self::PAGE)->post(self::ACTION, ['reason' => 'Left the door propped open.']);

        $this->from(self::PAGE.'?tab=standing')->post(self::ACTION, $this->answer($this->drawnState(), '123456'))
            ->assertRedirect(self::PAGE)
            ->assertSessionHas('admin.refusal.code', 'alreadySuspended')
            ->assertSessionHas('admin.refusal.message', 'This person is already suspended.')
            ->assertSessionHas('admin.refusal.form', 'suspend')
            ->assertSessionHasInput('reason', 'Left the door propped open.');
        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/frontendProofs'), 'A refusal after the proof is shown, never asked again.');
    }

    public function test_a_suspension_still_asking_for_a_proof_after_one_was_given_is_refused_and_not_asked_again(): void
    {
        $this->holding(PermissionKey::MembersPersonSuspend, PermissionKey::MembersPersonView);
        $this->api->always('GET', '/api/v1/people/'.self::OTHER, 200, self::person(self::OTHER));
        $this->api->always('PUT', self::SUSPENSION, 403, self::refusal('freshProofNeeded', 'Prove it is you first.'));
        $this->api->answer('POST', '/api/v1/frontendProofs', 200, self::begun());
        $this->api->answer('POST', self::ANSWERS, 204);
        $this->from(self::PAGE)->post(self::ACTION, ['reason' => 'Left the door propped open.']);

        $this->post(self::ACTION, $this->answer($this->drawnState(), '123456'))
            ->assertRedirect('http://localhost'.self::PAGE)
            ->assertSessionHas('admin.refusal.code', 'freshProofNeeded');

        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/frontendProofs'));
        $this->assertNull(session(FreshProofs::DIALOG_KEY), 'No dialog is drawn again.');
    }

    public function test_a_suspension_refused_for_the_second_factor_asks_the_proof_at_once_and_one_answer_does_both(): void
    {
        $this->holding(PermissionKey::MembersPersonSuspend, PermissionKey::MembersPersonView);
        $this->api->always('GET', '/api/v1/people/'.self::OTHER, 200, self::person(self::OTHER));
        $this->api->answer('PUT', self::SUSPENSION, 403, self::refusal('secondFactorNeeded', 'Give your second factor again.'));
        $this->api->answer('PUT', self::SUSPENSION, 200, self::person(self::OTHER, ['suspended' => true]));
        $this->api->answer('POST', '/api/v1/frontendProofs', 200, self::begun());
        $this->api->answer('POST', self::ANSWERS, 204);

        $this->from(self::PAGE)->post(self::ACTION, ['reason' => 'Left the door propped open.'])->assertRedirect(self::PAGE);
        $page = $this->get(self::PAGE)->assertOk()->assertSee('<p data-testid="proof-action">'.self::WORDS.'</p>', false);

        $this->from(self::PAGE)->post(self::ACTION, $this->answer($this->stateDrawnIn((string) $page->getContent()), '123456'))->assertSessionHas('admin.done');

        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/frontendProofs/secondFactorAgainSteps'), 'The proof, which the operation declares, is asked in place of the second factor.');
        $this->assertCount(1, $this->api->callsTo('POST', self::ANSWERS));
        $this->assertCount(2, $this->api->callsTo('PUT', self::SUSPENSION));
    }

    public function test_a_suspension_refused_for_the_second_factor_again_after_the_answer_is_shown_refused_and_asked_no_more(): void
    {
        $this->holding(PermissionKey::MembersPersonSuspend, PermissionKey::MembersPersonView);
        $this->api->always('GET', '/api/v1/people/'.self::OTHER, 200, self::person(self::OTHER));
        $this->api->always('PUT', self::SUSPENSION, 403, self::refusal('secondFactorNeeded', 'Give your second factor again.'));
        $this->api->answer('POST', '/api/v1/frontendProofs', 200, self::begun());
        $this->api->answer('POST', self::ANSWERS, 204);
        $this->from(self::PAGE)->post(self::ACTION, ['reason' => 'Left the door propped open.']);

        $this->from(self::PAGE)->post(self::ACTION, $this->answer($this->drawnState(), '123456'))
            ->assertRedirect(self::PAGE)
            ->assertSessionHas('admin.refusal.code', 'secondFactorNeeded');

        $this->assertSame([], session(FreshProofs::SESSION_KEY), 'Nothing is kept to ask a third time.');
        $this->assertCount(2, $this->api->callsTo('PUT', self::SUSPENSION));
        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/frontendProofs'));
    }

    public function test_a_form_whose_proof_has_run_out_is_gone_from_the_session_store_and_not_only_unanswered(): void
    {
        $this->asksAProof(expiresIn: '+10 minutes');
        $this->from(self::PAGE)->post(self::ACTION, ['reason' => 'A reason with a secret in it.']);
        $state = $this->drawnState();
        $this->assertCount(1, (array) session(FreshProofs::SESSION_KEY));

        $this->travel(11)->minutes();
        $this->get(self::PAGE)->assertOk();

        $this->assertSame([], session(FreshProofs::SESSION_KEY), 'The run-out form, and what was typed in it, is dropped from the store.');
        $this->assertStringNotContainsString('A reason with a secret in it.', (string) json_encode($this->app->make('session.store')->all()));
        $this->post(self::ACTION, $this->answer($state, '123456'))->assertNotFound()->assertSee('data-testid="nothingWaits"', false);
        $this->assertSame([], $this->api->callsTo('POST', self::ANSWERS));
    }

    public function test_cancel_drops_the_form_and_goes_back_to_the_page_with_no_dialog(): void
    {
        $this->asksAProof();
        $this->from(self::PAGE)->post(self::ACTION, ['reason' => 'Left the door propped open.']);
        $state = $this->drawnState();

        $this->get('/confirm/cancel?state='.$state)->assertRedirect(self::PAGE);

        $this->assertSame([], session(FreshProofs::SESSION_KEY));
        $this->get(self::PAGE)->assertOk()->assertDontSee('data-testid="confirmDialog"', false);
        $this->post(self::ACTION, $this->answer($state, '123456'))->assertNotFound();
        $this->assertCount(1, $this->api->callsTo('PUT', self::SUSPENSION));
        $this->get('/confirm/cancel?state=notOneThatWaits')->assertRedirect('/admin');
    }

    public function test_an_answer_whose_state_waits_for_another_form_or_for_nothing_sends_nothing(): void
    {
        $this->asksAProof();
        $this->from(self::PAGE)->post(self::ACTION, ['reason' => 'Left the door propped open.']);
        $state = $this->drawnState();

        $this->post('/admin/people/'.self::OTHER.'/reinstatement', $this->answer($state, '123456'))->assertNotFound()->assertSee('Nothing waits');
        $this->post(self::ACTION, $this->answer('notTheState', '123456'))->assertNotFound();
        $this->post('/confirm', $this->answer($state, '123456'))->assertNotFound();

        $this->assertSame([], $this->api->callsTo('POST', self::ANSWERS));
        $this->assertCount(1, $this->api->callsTo('PUT', self::SUSPENSION));
        $this->assertIsArray(session(FreshProofs::SESSION_KEY.'.'.$state), 'The form still waits for its own answer.');
    }

    public function test_while_the_api_cannot_say_who_is_signed_in_the_answer_sends_nothing_and_the_form_waits(): void
    {
        $this->asksAProof();
        $this->from(self::PAGE)->post(self::ACTION, ['reason' => 'Left the door propped open.']);
        $state = $this->drawnState();
        $this->api->always('GET', '/api/v1/tokens/current', 503, self::refusal('unavailable', 'The system cannot answer just now.'));
        $this->app->forgetScopedInstances();

        $this->post(self::ACTION, $this->answer($state, '123456'))->assertStatus(503)->assertSee('data-testid="confirmUnreachable"', false);

        $this->assertSame([], $this->api->callsTo('POST', self::ANSWERS));
        $this->assertIsArray(session(FreshProofs::SESSION_KEY.'.'.$state), 'The form still waits.');
        $this->assertFalse(app(FreshProofs::class)->wasSent($state), 'It can still be answered.');
    }

    public function test_a_proof_the_api_will_not_begin_is_its_refusal_beside_the_form_and_nothing_waits(): void
    {
        $this->holding(PermissionKey::MembersPersonSuspend);
        $this->api->answer('DELETE', self::SUSPENSION, 403, self::refusal('freshProofNeeded', 'Prove it is you first.'));
        $this->api->answer('POST', '/api/v1/frontendProofs', 422, self::refusal('noProofAsked', 'This action does not ask you to prove it is you.'));

        $this->post('/admin/people/'.self::OTHER.'/reinstatement')
            ->assertRedirect('http://localhost'.self::PAGE)
            ->assertSessionHas('admin.refusal.code', 'noProofAsked')
            ->assertSessionHas('admin.refusal.form', 'reinstate');
        $this->assertNull(session(FreshProofs::SESSION_KEY));
    }

    public function test_an_action_that_needs_no_proof_never_begins_one(): void
    {
        $this->holding(PermissionKey::MembersPersonCorrect);
        $this->api->answerOutsideTheContract('PUT', '/api/v1/people/'.self::OTHER.'/name', 403, self::refusal('freshProofNeeded', 'Prove it is you first.'));

        $this->post('/admin/people/'.self::OTHER.'/name', ['name' => 'A Name'])->assertSessionHas('admin.refusal.code', 'freshProofNeeded');

        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/frontendProofs'));
    }

    public function test_a_proof_that_asks_the_password_in_use_draws_it_beside_each_way_and_sends_it_with_the_answer(): void
    {
        $this->asksAProof(ways: ['password'], passwordInUse: true);
        $this->api->answer('POST', self::ANSWERS, 204);
        $this->api->answer('PUT', self::SUSPENSION, 200, self::person(self::OTHER, ['suspended' => true]));
        $this->from(self::PAGE)->post(self::ACTION, ['reason' => 'Left the door propped open.']);

        $page = $this->get(self::PAGE)->assertOk();
        $page->assertSee('With your password')->assertSee('Password in use')->assertSee('name="passwordInUse"', false)
            ->assertDontSee('With a code from your authenticator app');

        $this->from(self::PAGE)->post(self::ACTION, ['passwordInUse' => 'TheOldOne'] + $this->answer($this->stateDrawnIn((string) $page->getContent()), 'TheOldOne', 'password'))->assertSessionHas('admin.done');

        $this->assertSame([['way' => 'password', 'answer' => 'TheOldOne', 'passwordInUse' => 'TheOldOne']], array_column($this->api->callsTo('POST', self::ANSWERS), 'body'));
        $this->assertSame(['reason' => 'Left the door propped open.'], $this->api->callsTo('PUT', self::SUSPENSION)[1]['body']);
    }

    public function test_a_passkey_way_draws_a_form_for_the_passkey_script_with_the_challenge_and_loads_the_script(): void
    {
        $this->asksAProof(ways: ['passkeyOrSecurityKey', 'recoveryCode'], passkeyOptions: ['challenge' => 'Q2hhbGxlbmdl', 'rpId' => 'frontend.mh.test', 'allowCredentials' => []], elsewhere: false);
        $this->from(self::PAGE)->post(self::ACTION, ['reason' => 'Left the door propped open.']);

        $page = $this->get(self::PAGE)->assertOk();

        $page->assertSee('With your passkey or security key')->assertSee('Use your passkey')->assertSee('data-mh-passkey="get"', false)
            ->assertSee('data-mh-passkey-options="{&quot;challenge&quot;:&quot;Q2hhbGxlbmdl&quot;', false)
            ->assertSee('name="way" value="passkeyOrSecurityKey"', false)->assertSee('name="answer" value=""', false)
            ->assertSee('/assets/passkey.js?v=', false)->assertSee('/assets/confirm.js?v=', false);
        self::assertNothingInline($page);
    }

    public function test_a_person_whose_passkeys_belong_elsewhere_is_told_so_beside_the_recovery_code(): void
    {
        $this->asksAProof(ways: ['recoveryCode'], elsewhere: true);
        $this->from(self::PAGE)->post(self::ACTION, ['reason' => 'Left the door propped open.']);

        $this->get(self::PAGE)->assertOk()->assertSee('data-testid="passkeyElsewhere"', false)->assertSee('With a recovery code')
            ->assertDontSee('With your passkey or security key');
    }

    public function test_a_person_with_only_an_emailed_link_is_offered_the_link_and_a_pressed_link_sends_the_form(): void
    {
        $this->asksAProof(ways: ['emailedLink']);
        $this->api->answer('POST', '/api/v1/frontendProofs/linkPresses', 200, ['freshProofId' => self::PROOF]);
        $this->api->answer('PUT', self::SUSPENSION, 200, self::person(self::OTHER, ['suspended' => true]));
        $this->from(self::PAGE)->post(self::ACTION, ['reason' => 'Left the door propped open.']);
        $state = $this->drawnState();

        $page = $this->get(self::PAGE)->assertOk();
        $page->assertSee('Email me a link')->assertSee('action="/confirm/linkRequest"', false)->assertDontSee('name="answer"', false);
        $this->assertSame($state, app(FreshProofs::class)->waitingForProof(self::PROOF)[0] ?? null, 'The opened link finds the form that waits for its proof.');
        $this->linkLanded();

        $this->post(self::ACTION, [FreshProofs::STATE_FIELD => $state, FreshProofs::WAY_FIELD => 'emailedLink'])->assertSessionHas('admin.done');

        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/frontendProofs/linkPresses'));
        $this->assertSame(['reason' => 'Left the door propped open.'], $this->api->callsTo('PUT', self::SUSPENSION)[1]['body']);
    }

    public function test_the_dialogs_link_button_asks_for_the_link_of_the_form_that_waits_and_its_press_sends_the_form(): void
    {
        $this->asksAProof(ways: ['emailedLink']);
        $this->api->answer('POST', '/api/v1/frontendProofs/'.self::PROOF.'/links', 202);
        $this->api->answer('POST', '/api/v1/frontendProofs/linkPresses', 200, ['freshProofId' => self::PROOF]);
        $this->api->answer('PUT', self::SUSPENSION, 200, self::person(self::OTHER, ['suspended' => true]));
        $this->from(self::PAGE)->post(self::ACTION, ['reason' => 'Left the door propped open.']);
        $state = $this->drawnState();
        $page = (string) $this->get(self::PAGE)->getContent();
        $this->assertSame(1, preg_match('#<form method="post" action="/confirm/linkRequest">(.*?)</form>#s', $page, $form), 'The dialog draws the link form.');
        preg_match_all('#<input type="hidden" name="([^"]+)" value="([^"]*)">#', $form[1] ?? '', $fields, PREG_SET_ORDER);
        $press = [];
        foreach ($fields as $field) {
            $press[$field[1]] = html_entity_decode($field[2]);
        }
        $this->assertSame([RequestProofLink::PROOF_FIELD => self::PROOF], array_diff_key($press, ['_token' => true]), 'The press names the proof alone: what it is for is derived from the kept form.');
        $this->assertArrayNotHasKey(FreshProofs::STATE_FIELD, $press, 'The dialog\'s middleware never takes the request for an answer.');

        $this->post('/confirm/linkRequest', $press)->assertOk()->assertSee('data-testid="confirmLinkSent"', false);
        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/frontendProofs/'.self::PROOF.'/links'));
        $this->assertCount(1, $this->api->callsTo('PUT', self::SUSPENSION), 'Nothing was sent yet.');
        $this->linkLanded();

        $this->post(self::ACTION, [FreshProofs::STATE_FIELD => $state, FreshProofs::WAY_FIELD => 'emailedLink'])->assertSessionHas('admin.done');
        $this->assertSame(['reason' => 'Left the door propped open.'], $this->api->callsTo('PUT', self::SUSPENSION)[1]['body']);
    }

    public function test_a_pressed_link_for_another_proof_sends_nothing(): void
    {
        $this->asksAProof(ways: ['emailedLink']);
        $this->api->answer('POST', '/api/v1/frontendProofs/linkPresses', 200, ['freshProofId' => 'AnotherProofEntirely01']);
        $this->from(self::PAGE)->post(self::ACTION, ['reason' => 'Left the door propped open.']);

        $this->from(self::PAGE)->post(self::ACTION, [FreshProofs::STATE_FIELD => $this->drawnState(), FreshProofs::WAY_FIELD => 'emailedLink'])->assertRedirect(self::PAGE);

        $this->get(self::PAGE)->assertSee('data-testid="confirmError"', false)->assertSee('That link was for another action.');
        $this->assertCount(1, $this->api->callsTo('PUT', self::SUSPENSION));
    }

    public function test_a_form_that_holds_a_sign_in_secret_is_never_kept(): void
    {
        $this->asksAProof();

        $this->from(self::PAGE)->post(self::ACTION, ['reason' => 'Left the door propped open.', 'password' => 'NeverKeptHere']);

        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/frontendProofs'));
        $this->assertNull(session(FreshProofs::SESSION_KEY));
        $this->assertStringNotContainsString('NeverKeptHere', serialize($this->app['session.store']->all()));
    }

    /**
     * Script a suspension the API refuses until a fresh proof is given, and the proof it begins.
     *
     * @param  list<string>  $ways  The ways the proof offers.
     * @param  bool  $passwordInUse  Whether it also asks the password in use.
     * @param  ?array<string, mixed>  $passkeyOptions  The passkey's challenge.
     * @param  bool  $elsewhere  Whether the person's passkeys belong elsewhere.
     * @param  string  $expiresIn  When the proof runs out, from now.
     */
    private function asksAProof(array $ways = ['authenticatorCode', 'recoveryCode'], bool $passwordInUse = false, ?array $passkeyOptions = null, bool $elsewhere = false, string $expiresIn = '+10 minutes'): void
    {
        $this->holding(PermissionKey::MembersPersonSuspend, PermissionKey::MembersPersonView);
        $this->api->always('GET', '/api/v1/people/'.self::OTHER, 200, self::person(self::OTHER));
        $this->api->answer('PUT', self::SUSPENSION, 403, self::refusal('freshProofNeeded', 'Prove it is you first.'));
        $this->api->always('POST', '/api/v1/frontendProofs', 200, self::begun($ways, $passwordInUse, $passkeyOptions, $elsewhere, $expiresIn));
    }

    /**
     * A proof begun, as the API answers it.
     *
     * @param  list<string>  $ways  The ways it offers.
     * @param  bool  $passwordInUse  Whether it also asks the password in use.
     * @param  ?array<string, mixed>  $passkeyOptions  The passkey's challenge.
     * @param  bool  $elsewhere  Whether the person's passkeys belong elsewhere.
     * @param  string  $expiresIn  When it runs out, from now.
     * @return array<string, mixed>
     */
    private static function begun(array $ways = ['authenticatorCode', 'recoveryCode'], bool $passwordInUse = false, ?array $passkeyOptions = null, bool $elsewhere = false, string $expiresIn = '+10 minutes'): array
    {
        return ['id' => self::PROOF, 'action' => self::WORDS, 'records' => [], 'ways' => $ways, 'passwordInUse' => $passwordInUse, 'passkeyOptions' => $passkeyOptions, 'elsewhere' => $elsewhere, 'expiresAt' => self::at($expiresIn)];
    }

    /**
     * The dialog's answer with a state.
     *
     * @param  string  $state  The state.
     * @param  string  $answer  What is typed.
     * @param  string  $way  The way.
     * @return array<string, string>
     */
    private function answer(string $state, string $answer, string $way = 'authenticatorCode'): array
    {
        return [FreshProofs::STATE_FIELD => $state, FreshProofs::WAY_FIELD => $way, FreshProofs::ANSWER_FIELD => $answer];
    }

    /**
     * The state of the dialog kept for the next page.
     */
    private function drawnState(): string
    {
        $dialog = session(FreshProofs::DIALOG_KEY);
        $this->assertIsArray($dialog, 'A dialog is kept for the page.');
        $this->assertIsString($dialog['state']);

        return $dialog['state'];
    }

    /**
     * The proof's emailed link, opened in this browser by the person signed in.
     */
    private function linkLanded(): void
    {
        $this->withSession([ProofLinks::LANDING_KEY => (new LinkLanding(LandingOutcome::Opened, self::ME, self::PROOF, self::WORDS))->toArray()]);
    }

    /**
     * The keys of a stored array, sorted.
     *
     * @param  array<array-key, mixed>  $stored  The array.
     * @return list<array-key>
     */
    private static function sortedKeys(array $stored): array
    {
        $keys = array_keys($stored);
        sort($keys);

        return $keys;
    }

    /**
     * The state a drawn dialog's forms carry.
     *
     * @param  string  $html  The page.
     */
    private function stateDrawnIn(string $html): string
    {
        $this->assertSame(1, preg_match('/name="'.FreshProofs::STATE_FIELD.'" value="([A-Za-z0-9_-]{32})"/', $html, $found), 'The dialog carries the state.');

        return $found[1] ?? '';
    }
}
