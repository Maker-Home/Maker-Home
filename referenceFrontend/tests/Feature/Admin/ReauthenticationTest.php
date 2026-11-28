<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\People\ShowPerson;
use App\Http\Controllers\ConfirmLink\RequestReauthenticationLink;
use App\Http\Middleware\AnswerModal;
use App\Services\Admin\Reauthentications;
use App\Services\ConfirmLink\ReauthenticationLinks;
use App\Support\ConfirmLink\LandingOutcome;
use App\Support\ConfirmLink\LinkLanding;
use Psr\Log\LoggerInterface;
use Tests\Support\Admin\ContractAnswers;
use Tests\Support\InPlace;
use Tests\Support\MemoryLogger;

/**
 * An action the API says needs a reauthentication (docs/design.md SEC-59, SEC-19, D200): the browser goes
 * back to the page the form came from with the one dialog over it, which says in the server's words what
 * is about to be done, and one answer gives the reauthentication and sends the form, with no further press.
 */
final class ReauthenticationTest extends AdminTestCase
{
    private const string SUSPENSION = '/api/v1/people/'.self::OTHER.'/suspend';

    private const string PAGE = '/admin/people/'.self::OTHER;

    private const string ACTION = '/admin/people/'.self::OTHER.'/suspension';

    private const string REAUTHENTICATION = 'ProofProofProofProof01';

    private const string ANSWERS = '/api/v1/frontendReauthentications/'.self::REAUTHENTICATION.'/answers';

    private const string WORDS = 'Suspend Other Person, who will not be able to sign in or open a door.';

    public function test_a_suspension_that_needs_a_reauthentication_draws_the_dialog_over_the_page_and_one_answer_sends_it(): void
    {
        $this->asksAReauthentication();
        $this->api->answer('POST', self::SUSPENSION, 200, self::person(self::OTHER, ['suspended' => true]));
        $this->api->answer('POST', self::ANSWERS, 204);

        $this->from(self::PAGE)->post(self::ACTION, ['reason' => 'Left the door propped open.', 'etag' => self::PERSON_TAG])->assertRedirect(self::PAGE);

        $this->assertSame([['operationId' => 'suspendPerson', 'pathParameters' => ['personId' => self::OTHER]]], array_column($this->api->callsTo('POST', '/api/v1/frontendReauthentications'), 'body'));
        $page = $this->get(self::PAGE)->assertOk();
        $page->assertSee('data-testid="confirmDialog"', false)->assertSee('<p data-testid="reauthentication-action">'.self::WORDS.'</p>', false)
            ->assertSee('With a code from your authenticator app')->assertSee('With a recovery code')
            ->assertDontSee('With your password')->assertDontSee('Email me a link')->assertDontSee('data-mh-passkey=', false)
            ->assertSee('action="'.self::ACTION.'"', false)
            ->assertSee('/assets/confirm.js?v=', false)->assertDontSee('/assets/passkey.js', false)
            ->assertSee('href="http://localhost/confirm/cancel?state=', false);
        $page->assertDontSee('Left the door propped open.');
        $dialog = (string) strstr((string) $page->getContent(), 'data-testid="confirmDialog"');
        $this->assertStringNotContainsString('name="_method"', (string) strstr($dialog, '</form>', true), 'The dialog sends the suspension as it was sent, by POST.');
        self::assertEveryFormCarriesTheToken($page);
        self::assertNothingInline($page);
        $state = $this->stateDrawnIn((string) $page->getContent());
        $this->get(self::PAGE)->assertOk()->assertSee('data-testid="confirmDialog"', false)->assertSee('value="'.$state.'"', false);
        $this->api->always('GET', '/api/v1/plans', 200, ContractAnswers::list([]));
        $this->api->always('GET', '/api/v1/documents', 200, ContractAnswers::list([]));
        $this->get('/join')->assertOk()->assertDontSee('data-testid="confirmDialog"', false);
        // A reload or Back draws it again while the form waits.
        $this->get(self::PAGE)->assertOk()->assertSee('data-testid="confirmDialog"', false);

        $this->from(self::PAGE)->post(self::ACTION, $this->answer($state, '123456'))->assertSessionHas('admin.done');

        $this->assertSame([['way' => 'authenticatorCode', 'answer' => '123456']], array_column($this->api->callsTo('POST', self::ANSWERS), 'body'));
        $sent = $this->api->callsTo('POST', self::SUSPENSION);
        $this->assertCount(2, $sent);
        $this->assertSame(['reason' => 'Left the door propped open.'], $sent[1]['body'], 'The form is sent as it was typed, on the one press.');
        $this->assertSame([], session(Reauthentications::SESSION_KEY), 'Nothing waits once it is sent.');

        $this->post(self::ACTION, $this->answer($state, '123456'))->assertStatus(409)
            ->assertSee('data-testid="alreadySent"', false)->assertSee('cannot be shown again');
        $this->assertCount(2, $this->api->callsTo('POST', self::SUSPENSION), 'A second press sends nothing.');
        $this->assertCount(1, $this->api->callsTo('POST', self::ANSWERS), 'A second press calls nothing.');
        $this->get(self::PAGE)->assertOk()->assertDontSee('data-testid="confirmDialog"', false);
    }

    public function test_a_second_press_that_waited_behind_the_first_on_the_session_before_the_reauthentication_is_told_it_was_sent_and_keeps_the_browsers_new_session(): void
    {
        $this->asksAReauthentication();
        $this->api->answer('POST', self::SUSPENSION, 200, self::person(self::OTHER, ['suspended' => true]));
        $this->api->answer('POST', self::ANSWERS, 204);
        $this->from(self::PAGE)->post(self::ACTION, ['reason' => 'Left the door propped open.', 'etag' => self::PERSON_TAG]);
        $state = $this->drawnState();
        $store = $this->app->make('session.store');
        $before = $store->getId();

        $this->withCookie('__Host-mhSession', $before)->from(self::PAGE)->post(self::ACTION, $this->answer($state, '123456'))->assertSessionHas('admin.done');
        $this->assertNotSame($before, $store->getId());
        $store->flush();

        $queued = $this->withCookie('__Host-mhSession', $before)->post(self::ACTION, $this->answer($state, '123456'));

        $queued->assertStatus(409)->assertSee('data-testid="alreadySent"', false);
        $queued->assertCookieMissing('__Host-mhSession');
        $this->assertCount(2, $this->api->callsTo('POST', self::SUSPENSION), 'The press that waited sends nothing.');
        $this->assertCount(1, $this->api->callsTo('POST', self::ANSWERS), 'And calls nothing.');
    }

    public function test_the_confirm_press_cannot_change_the_kept_form_or_add_to_it(): void
    {
        $this->asksAReauthentication();
        $this->api->answer('POST', self::ANSWERS, 204);
        $this->api->answer('POST', self::SUSPENSION, 200, self::person(self::OTHER, ['suspended' => true]));
        $this->from(self::PAGE)->post(self::ACTION, ['reason' => 'Left the door propped open.', 'etag' => self::PERSON_TAG]);

        $this->from(self::PAGE)->post(self::ACTION, ['reason' => 'Another reason typed with the answer.', 'extra' => 'A field the form never had.'] + $this->answer($this->drawnState(), '123456'))->assertSessionHas('admin.done');

        $this->assertSame(['reason' => 'Left the door propped open.'], $this->api->callsTo('POST', self::SUSPENSION)[1]['body'], 'The API receives exactly the fields first typed.');
    }

    public function test_a_wrong_answer_draws_the_dialog_again_in_the_servers_words_and_the_form_still_waits(): void
    {
        $this->asksAReauthentication();
        $this->api->answer('POST', self::ANSWERS, 400, self::refusal('malformed', 'That did not work.', ['answer' => 'That code is not the one your app shows now.']));
        $this->api->answer('POST', self::ANSWERS, 204);
        $this->api->answer('POST', self::SUSPENSION, 200, self::person(self::OTHER, ['suspended' => true]));
        $this->from(self::PAGE)->post(self::ACTION, ['reason' => 'Left the door propped open.', 'etag' => self::PERSON_TAG]);
        $state = $this->drawnState();

        $this->from(self::PAGE)->post(self::ACTION, $this->answer($state, '999111'))->assertRedirect(self::PAGE);

        $page = $this->get(self::PAGE)->assertOk();
        $page->assertSee('data-testid="confirmError"', false)->assertSee('That code is not the one your app shows now.')
            ->assertSee('value="'.$state.'"', false)->assertDontSee('value="999111"', false)->assertDontSee('>999111<', false);
        $this->assertCount(2, $this->api->callsTo('POST', '/api/v1/frontendReauthentications'), 'The reauthentication is begun again for fresh options.');
        $this->assertCount(1, $this->api->callsTo('POST', self::SUSPENSION), 'Nothing was sent.');
        $this->assertStringNotContainsString('999111', serialize($this->app['session.store']->all()));

        $this->from(self::PAGE)->post(self::ACTION, $this->answer($state, '123456'))->assertSessionHas('admin.done');
        $this->assertCount(2, $this->api->callsTo('POST', self::SUSPENSION));
    }

    public function test_the_answer_is_never_kept_logged_or_drawn_and_the_session_entry_from_before_the_reauthentication_is_destroyed(): void
    {
        $log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $log);
        $this->asksAReauthentication();
        $this->api->answer('POST', self::ANSWERS, 400, self::refusal('malformed', 'That did not work.', ['answer' => 'That code is not right.']));
        $this->api->answer('POST', self::ANSWERS, 204);
        $this->api->answer('POST', self::SUSPENSION, 200, self::person(self::OTHER, ['suspended' => true]));
        $this->from(self::PAGE)->post(self::ACTION, ['reason' => 'Left the door propped open.', 'etag' => self::PERSON_TAG]);
        $state = $this->drawnState();
        $this->from(self::PAGE)->post(self::ACTION, $this->answer($state, 'WrongCode4242'));
        $store = $this->app->make('session.store');
        $before = $store->getId();
        $handler = $store->getHandler();

        $this->assertNotSame('', $handler->read($before));

        $this->withCookie('__Host-mhSession', $before)->from(self::PAGE)->post(self::ACTION, $this->answer($state, 'RightCode5151'))->assertSessionHas('admin.done');

        $this->assertNotSame($before, $this->app->make('session.store')->getId(), 'The session id is replaced at the reauthentication.');
        $left = $this->app->make('session.store')->getEncrypter()->decrypt((string) $handler->read($before));
        $this->assertIsString($left);
        $left = unserialize($left);
        $this->assertIsArray($left);
        $this->assertSame(['_flash', '_token', 'reauthentications'], self::sortedKeys($left), 'The entry under the old id holds nothing but the mark that the press was sent.');
        $this->assertIsArray($left['reauthentications']);
        $this->assertSame(['leftBehind', 'sent'], self::sortedKeys($left['reauthentications']));
        $kept = serialize($this->app['session.store']->all()).json_encode($log->entries());
        foreach (['WrongCode4242', 'RightCode5151'] as $answer) {
            $this->assertStringNotContainsString($answer, $kept, 'An answer is in neither the session nor the log.');
        }
        $this->assertSame(['reason' => 'Left the door propped open.'], $this->api->callsTo('POST', self::SUSPENSION)[1]['body'], 'No field of the answer reaches the screen.');
    }

    public function test_a_suspension_refused_after_the_reauthentication_goes_back_to_the_persons_page_with_the_apis_words_and_the_reason_typed(): void
    {
        $this->asksAReauthentication();
        $this->api->answer('POST', self::ANSWERS, 204);
        $this->api->answer('POST', self::SUSPENSION, 409, self::refusal('alreadySuspended', 'This person is already suspended.'));
        $this->from(self::PAGE)->post(self::ACTION, ['reason' => 'Left the door propped open.', 'etag' => self::PERSON_TAG]);

        $this->from(self::PAGE.'?tab=standing')->post(self::ACTION, $this->answer($this->drawnState(), '123456'))
            ->assertRedirect(self::PAGE)
            ->assertSessionHas('admin.refusal.code', 'alreadySuspended')
            ->assertSessionHas('admin.refusal.message', 'This person is already suspended.')
            ->assertSessionHas('admin.refusal.form', 'suspend')
            ->assertSessionHasInput('reason', 'Left the door propped open.');
        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/frontendReauthentications'), 'A refusal after the reauthentication is shown, never asked again.');
    }

    public function test_a_suspension_still_asking_for_a_reauthentication_after_one_was_given_is_refused_and_not_asked_again(): void
    {
        $this->holding(PermissionKey::MembersPersonSuspend, PermissionKey::MembersPersonReinstate, PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView);
        $this->api->always('GET', '/api/v1/people/'.self::OTHER, 200, self::person(self::OTHER));
        $this->api->always('POST', self::SUSPENSION, 403, self::refusal('reauthenticationNeeded', 'Prove it is you first.'));
        $this->api->answer('POST', '/api/v1/frontendReauthentications', 200, self::begun());
        $this->api->answer('POST', self::ANSWERS, 204);
        $this->from(self::PAGE)->post(self::ACTION, ['reason' => 'Left the door propped open.', 'etag' => self::PERSON_TAG]);

        $this->post(self::ACTION, $this->answer($this->drawnState(), '123456'))
            ->assertRedirect('http://localhost'.self::PAGE)
            ->assertSessionHas('admin.refusal.code', 'reauthenticationNeeded');

        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/frontendReauthentications'));
        $this->assertNull(session(Reauthentications::DIALOG_KEY), 'No dialog is drawn again.');
    }

    public function test_a_suspension_refused_for_the_second_factor_asks_the_reauthentication_at_once_and_one_answer_does_both(): void
    {
        $this->holding(PermissionKey::MembersPersonSuspend, PermissionKey::MembersPersonReinstate, PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView);
        $this->api->always('GET', '/api/v1/people/'.self::OTHER, 200, self::person(self::OTHER));
        $this->api->answer('POST', self::SUSPENSION, 403, self::refusal('secondFactorNeeded', 'Give your second factor again.'));
        $this->api->answer('POST', self::SUSPENSION, 200, self::person(self::OTHER, ['suspended' => true]));
        $this->api->answer('POST', '/api/v1/frontendReauthentications', 200, self::begun());
        $this->api->answer('POST', self::ANSWERS, 204);

        $this->from(self::PAGE)->post(self::ACTION, ['reason' => 'Left the door propped open.', 'etag' => self::PERSON_TAG])->assertRedirect(self::PAGE);
        $page = $this->get(self::PAGE)->assertOk()->assertSee('<p data-testid="reauthentication-action">'.self::WORDS.'</p>', false);

        $this->from(self::PAGE)->post(self::ACTION, $this->answer($this->stateDrawnIn((string) $page->getContent()), '123456'))->assertSessionHas('admin.done');

        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/frontendReauthentications/secondFactorAgainSteps'), 'The reauthentication, which the operation declares, is asked in place of the second factor.');
        $this->assertCount(1, $this->api->callsTo('POST', self::ANSWERS));
        $this->assertCount(2, $this->api->callsTo('POST', self::SUSPENSION));
    }

    public function test_a_suspension_refused_for_the_second_factor_again_after_the_answer_is_shown_refused_and_asked_no_more(): void
    {
        $this->holding(PermissionKey::MembersPersonSuspend, PermissionKey::MembersPersonReinstate, PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView);
        $this->api->always('GET', '/api/v1/people/'.self::OTHER, 200, self::person(self::OTHER));
        $this->api->always('POST', self::SUSPENSION, 403, self::refusal('secondFactorNeeded', 'Give your second factor again.'));
        $this->api->answer('POST', '/api/v1/frontendReauthentications', 200, self::begun());
        $this->api->answer('POST', self::ANSWERS, 204);
        $this->from(self::PAGE)->post(self::ACTION, ['reason' => 'Left the door propped open.', 'etag' => self::PERSON_TAG]);

        $this->from(self::PAGE)->post(self::ACTION, $this->answer($this->drawnState(), '123456'))
            ->assertRedirect(self::PAGE)
            ->assertSessionHas('admin.refusal.code', 'secondFactorNeeded');

        $this->assertSame([], session(Reauthentications::SESSION_KEY), 'Nothing is kept to ask a third time.');
        $this->assertCount(2, $this->api->callsTo('POST', self::SUSPENSION));
        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/frontendReauthentications'));
    }

    public function test_a_form_whose_reauthentication_has_run_out_is_gone_from_the_session_store_and_not_only_unanswered(): void
    {
        $this->asksAReauthentication(expiresIn: '+10 minutes');
        $this->from(self::PAGE)->post(self::ACTION, ['reason' => 'A reason with a secret in it.', 'etag' => self::PERSON_TAG]);
        $state = $this->drawnState();
        $this->assertCount(1, (array) session(Reauthentications::SESSION_KEY));

        $this->travel(11)->minutes();
        $this->get(self::PAGE)->assertOk();

        $this->assertSame([], session(Reauthentications::SESSION_KEY), 'The run-out form, and what was typed in it, is dropped from the store.');
        $this->assertStringNotContainsString('A reason with a secret in it.', (string) json_encode($this->app->make('session.store')->all()));
        $this->post(self::ACTION, $this->answer($state, '123456'))->assertNotFound()->assertSee('data-testid="nothingWaits"', false);
        $this->assertSame([], $this->api->callsTo('POST', self::ANSWERS));
    }

    public function test_cancel_drops_the_form_and_goes_back_to_the_page_with_no_dialog(): void
    {
        $this->asksAReauthentication();
        $this->from(self::PAGE)->post(self::ACTION, ['reason' => 'Left the door propped open.', 'etag' => self::PERSON_TAG]);
        $state = $this->drawnState();

        $this->get('/confirm/cancel?state='.$state)->assertRedirect(self::PAGE);

        $this->assertSame([], session(Reauthentications::SESSION_KEY));
        $this->get(self::PAGE)->assertOk()->assertDontSee('data-testid="confirmDialog"', false);
        $this->post(self::ACTION, $this->answer($state, '123456'))->assertNotFound();
        $this->assertCount(1, $this->api->callsTo('POST', self::SUSPENSION));
        $this->get('/confirm/cancel?state=notOneThatWaits')->assertRedirect('/admin');
    }

    public function test_an_answer_whose_state_waits_for_another_form_or_for_nothing_sends_nothing(): void
    {
        $this->asksAReauthentication();
        $this->from(self::PAGE)->post(self::ACTION, ['reason' => 'Left the door propped open.', 'etag' => self::PERSON_TAG]);
        $state = $this->drawnState();

        $this->post('/admin/people/'.self::OTHER.'/reinstatement', $this->answer($state, '123456'))->assertNotFound()->assertSee('Nothing waits');
        $this->post(self::ACTION, $this->answer('notTheState', '123456'))->assertNotFound();
        $this->post('/confirm', $this->answer($state, '123456'))->assertNotFound();

        $this->assertSame([], $this->api->callsTo('POST', self::ANSWERS));
        $this->assertCount(1, $this->api->callsTo('POST', self::SUSPENSION));
        $this->assertIsArray(session(Reauthentications::SESSION_KEY.'.'.$state), 'The form still waits for its own answer.');
    }

    public function test_while_the_api_cannot_say_who_is_signed_in_the_answer_sends_nothing_and_the_form_waits(): void
    {
        $this->asksAReauthentication();
        $this->from(self::PAGE)->post(self::ACTION, ['reason' => 'Left the door propped open.', 'etag' => self::PERSON_TAG]);
        $state = $this->drawnState();
        $this->api->always('GET', '/api/v1/tokens/current', 503, self::refusal('unavailable', 'The system cannot answer just now.'));
        $this->app->forgetScopedInstances();

        $this->post(self::ACTION, $this->answer($state, '123456'))->assertStatus(503)->assertSee('data-testid="confirmUnreachable"', false);

        $this->assertSame([], $this->api->callsTo('POST', self::ANSWERS));
        $this->assertIsArray(session(Reauthentications::SESSION_KEY.'.'.$state), 'The form still waits.');
        $this->assertFalse(app(Reauthentications::class)->wasSent($state), 'It can still be answered.');
    }

    public function test_a_reauthentication_the_api_will_not_begin_is_its_refusal_beside_the_form_and_nothing_waits(): void
    {
        $this->holding(PermissionKey::MembersPersonSuspend);
        $this->api->answer('POST', '/api/v1/people/'.self::OTHER.'/reinstate', 403, self::refusal('reauthenticationNeeded', 'Prove it is you first.'));
        $this->api->answer('POST', '/api/v1/frontendReauthentications', 422, self::refusal('noReauthenticationAsked', 'This action does not ask you to prove it is you.'));

        $this->post('/admin/people/'.self::OTHER.'/reinstatement', ['etag' => self::PERSON_TAG])
            ->assertRedirect('http://localhost'.self::PAGE)
            ->assertSessionHas('admin.refusal.code', 'noReauthenticationAsked')
            ->assertSessionHas('admin.refusal.form', 'reinstate');
        $this->assertNull(session(Reauthentications::SESSION_KEY));
    }

    public function test_an_action_that_needs_no_reauthentication_never_begins_one(): void
    {
        $this->holding(PermissionKey::MembersDateOfBirthEdit, PermissionKey::MembersLegalNameEdit);
        $this->api->answerOutsideTheContract('PUT', '/api/v1/people/'.self::OTHER.'/legalName', 403, self::refusal('reauthenticationNeeded', 'Prove it is you first.'));

        $this->patch('/admin/people/'.self::OTHER, ['legalName' => 'A Name', 'etag' => self::PERSON_TAG])->assertSessionHas('admin.refusal.code', 'reauthenticationNeeded');

        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/frontendReauthentications'));
    }

    public function test_a_reauthentication_that_asks_the_password_in_use_draws_it_beside_each_way_and_sends_it_with_the_answer(): void
    {
        $this->asksAReauthentication(ways: ['password'], passwordInUse: true);
        $this->api->answer('POST', self::ANSWERS, 204);
        $this->api->answer('POST', self::SUSPENSION, 200, self::person(self::OTHER, ['suspended' => true]));
        $this->from(self::PAGE)->post(self::ACTION, ['reason' => 'Left the door propped open.', 'etag' => self::PERSON_TAG]);

        $page = $this->get(self::PAGE)->assertOk();
        $page->assertSee('With your password')->assertSee('Current password')->assertSee('name="passwordInUse"', false)
            ->assertDontSee('With a code from your authenticator app');

        $this->from(self::PAGE)->post(self::ACTION, ['passwordInUse' => 'TheOldOne'] + $this->answer($this->stateDrawnIn((string) $page->getContent()), 'TheOldOne', 'password'))->assertSessionHas('admin.done');

        $this->assertSame([['way' => 'password', 'answer' => 'TheOldOne', 'passwordInUse' => 'TheOldOne']], array_column($this->api->callsTo('POST', self::ANSWERS), 'body'));
        $this->assertSame(['reason' => 'Left the door propped open.'], $this->api->callsTo('POST', self::SUSPENSION)[1]['body']);
    }

    public function test_a_passkey_way_draws_a_form_for_the_passkey_script_with_the_challenge_and_loads_the_script(): void
    {
        $this->asksAReauthentication(ways: ['passkeyOrSecurityKey', 'recoveryCode'], passkeyOptions: ['challenge' => 'Q2hhbGxlbmdl', 'rpId' => 'frontend.mh.test', 'allowCredentials' => []], elsewhere: false);
        $this->from(self::PAGE)->post(self::ACTION, ['reason' => 'Left the door propped open.', 'etag' => self::PERSON_TAG]);

        $page = $this->get(self::PAGE)->assertOk();

        $page->assertSee('With your passkey or security key')->assertSee('Use your passkey')->assertSee('data-mh-passkey="get"', false)
            ->assertSee('data-mh-passkey-options="{&quot;challenge&quot;:&quot;Q2hhbGxlbmdl&quot;', false)
            ->assertSee('name="way" value="passkeyOrSecurityKey"', false)->assertSee('name="answer" value=""', false)
            ->assertSee('/assets/passkey.js?v=', false)->assertSee('/assets/confirm.js?v=', false);
        self::assertNothingInline($page);
    }

    public function test_a_person_whose_passkeys_belong_elsewhere_is_told_so_beside_the_recovery_code(): void
    {
        $this->asksAReauthentication(ways: ['recoveryCode'], elsewhere: true);
        $this->from(self::PAGE)->post(self::ACTION, ['reason' => 'Left the door propped open.', 'etag' => self::PERSON_TAG]);

        $this->get(self::PAGE)->assertOk()->assertSee('data-testid="passkeyElsewhere"', false)->assertSee('With a recovery code')
            ->assertDontSee('With your passkey or security key');
    }

    public function test_a_person_with_only_an_emailed_link_is_offered_the_link_and_a_pressed_link_sends_the_form(): void
    {
        $this->asksAReauthentication(ways: ['emailedLink']);
        $this->api->answer('POST', '/api/v1/frontendReauthentications/linkPresses', 200, ['reauthenticationId' => self::REAUTHENTICATION]);
        $this->api->answer('POST', self::SUSPENSION, 200, self::person(self::OTHER, ['suspended' => true]));
        $this->from(self::PAGE)->post(self::ACTION, ['reason' => 'Left the door propped open.', 'etag' => self::PERSON_TAG]);
        $state = $this->drawnState();

        $page = $this->get(self::PAGE)->assertOk();
        $page->assertSee('Email me a link')->assertSee('action="/confirm/linkRequest"', false)->assertDontSee('name="answer"', false);
        $this->assertSame($state, app(Reauthentications::class)->waitingForReauthentication(self::REAUTHENTICATION)[0] ?? null, 'The opened link finds the form that waits for its reauthentication.');
        $this->linkLanded();

        $this->post(self::ACTION, [Reauthentications::STATE_FIELD => $state, Reauthentications::WAY_FIELD => 'emailedLink'])->assertSessionHas('admin.done');

        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/frontendReauthentications/linkPresses'));
        $this->assertSame(['reason' => 'Left the door propped open.'], $this->api->callsTo('POST', self::SUSPENSION)[1]['body']);
    }

    public function test_the_dialogs_link_button_asks_for_the_link_of_the_form_that_waits_and_its_press_sends_the_form(): void
    {
        $this->asksAReauthentication(ways: ['emailedLink']);
        $this->api->answer('POST', '/api/v1/frontendReauthentications/'.self::REAUTHENTICATION.'/links', 202);
        $this->api->answer('POST', '/api/v1/frontendReauthentications/linkPresses', 200, ['reauthenticationId' => self::REAUTHENTICATION]);
        $this->api->answer('POST', self::SUSPENSION, 200, self::person(self::OTHER, ['suspended' => true]));
        $this->from(self::PAGE)->post(self::ACTION, ['reason' => 'Left the door propped open.', 'etag' => self::PERSON_TAG]);
        $state = $this->drawnState();
        $page = (string) $this->get(self::PAGE)->getContent();
        $this->assertSame(1, preg_match('#<form method="post" action="/confirm/linkRequest" data-mh-page(?:="")?>(.*?)</form>#s', $page, $form), 'The dialog draws the link form.');
        preg_match_all('#<input type="hidden" name="([^"]+)" value="([^"]*)">#', $form[1] ?? '', $fields, PREG_SET_ORDER);
        $press = [];
        foreach ($fields as $field) {
            $press[$field[1]] = html_entity_decode($field[2]);
        }
        $this->assertSame([RequestReauthenticationLink::REAUTHENTICATION_FIELD => self::REAUTHENTICATION], array_diff_key($press, ['_token' => true]), 'The press names the reauthentication alone: what it is for is derived from the kept form.');
        $this->assertArrayNotHasKey(Reauthentications::STATE_FIELD, $press, 'The dialog\'s middleware never takes the request for an answer.');

        $this->post('/confirm/linkRequest', $press)->assertOk()->assertSee('data-testid="confirmLinkSent"', false);
        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/frontendReauthentications/'.self::REAUTHENTICATION.'/links'));
        $this->assertCount(1, $this->api->callsTo('POST', self::SUSPENSION), 'Nothing was sent yet.');
        $this->linkLanded();

        $this->post(self::ACTION, [Reauthentications::STATE_FIELD => $state, Reauthentications::WAY_FIELD => 'emailedLink'])->assertSessionHas('admin.done');
        $this->assertSame(['reason' => 'Left the door propped open.'], $this->api->callsTo('POST', self::SUSPENSION)[1]['body']);
    }

    public function test_a_pressed_link_for_another_reauthentication_sends_nothing(): void
    {
        $this->asksAReauthentication(ways: ['emailedLink']);
        $this->api->answer('POST', '/api/v1/frontendReauthentications/linkPresses', 200, ['reauthenticationId' => 'AnotherProofEntirely01']);
        $this->from(self::PAGE)->post(self::ACTION, ['reason' => 'Left the door propped open.', 'etag' => self::PERSON_TAG]);

        $this->from(self::PAGE)->post(self::ACTION, [Reauthentications::STATE_FIELD => $this->drawnState(), Reauthentications::WAY_FIELD => 'emailedLink'])->assertRedirect(self::PAGE);

        $this->get(self::PAGE)->assertSee('data-testid="confirmError"', false)->assertSee('That link was for another action.');
        $this->assertCount(1, $this->api->callsTo('POST', self::SUSPENSION));
    }

    public function test_a_form_that_holds_a_sign_in_secret_is_never_kept(): void
    {
        $this->asksAReauthentication();

        $this->from(self::PAGE)->post(self::ACTION, ['reason' => 'Left the door propped open.', 'password' => 'NeverKeptHere', 'etag' => self::PERSON_TAG]);

        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/frontendReauthentications'));
        $this->assertNull(session(Reauthentications::SESSION_KEY));
        $this->assertStringNotContainsString('NeverKeptHere', serialize($this->app['session.store']->all()));
    }

    public function test_a_press_sent_in_place_that_needs_a_reauthentication_comes_back_as_the_page_with_the_dialog_and_one_answer_carries_it_out_once(): void
    {
        $this->asksAReauthentication();
        $this->api->answer('POST', self::SUSPENSION, 200, self::person(self::OTHER, ['suspended' => true]));
        $this->api->answer('POST', self::ANSWERS, 204);

        $this->call('POST', self::ACTION, ['reason' => 'Left the door propped open.', 'etag' => self::PERSON_TAG], [], [], InPlace::pressed(ShowPerson::STANDING, 'http://localhost'.self::PAGE))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, self::PAGE);
        $page = (string) $this->get(self::PAGE, InPlace::read(ShowPerson::STANDING))->assertOk()->getContent();
        $state = $this->stateDrawnIn($page);
        $this->from(self::PAGE)->post(self::ACTION, $this->answer($state, '123456'))->assertSessionHas('admin.done');

        $this->assertStringContainsString('data-testid="confirmDialog"', $page, 'The page the script reads draws the dialog, so the script opens that page whole.');
        $this->assertStringNotContainsString('data-testid="confirmDialog"', InPlace::part($page, 'personHead'), 'The dialog is never drawn into a part.');
        $sent = $this->api->callsTo('POST', self::SUSPENSION);
        $this->assertCount(2, $sent, 'Refused once for the reauthentication, then carried out once.');
        $this->assertSame(['reason' => 'Left the door propped open.'], $sent[1]['body']);
        $this->assertCount(1, $this->api->callsTo('POST', self::ANSWERS));
    }

    /**
     * Script a suspension the API refuses until a reauthentication is given, and the reauthentication it begins.
     *
     * @param  list<string>  $ways  The ways the reauthentication offers.
     * @param  bool  $passwordInUse  Whether it also asks the password in use.
     * @param  ?array<string, mixed>  $passkeyOptions  The passkey's challenge.
     * @param  bool  $elsewhere  Whether the person's passkeys belong elsewhere.
     * @param  string  $expiresIn  When the reauthentication runs out, from now.
     */
    private function asksAReauthentication(array $ways = ['authenticatorCode', 'recoveryCode'], bool $passwordInUse = false, ?array $passkeyOptions = null, bool $elsewhere = false, string $expiresIn = '+10 minutes'): void
    {
        $this->holding(PermissionKey::MembersPersonSuspend, PermissionKey::MembersPersonReinstate, PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView);
        $this->api->always('GET', '/api/v1/people/'.self::OTHER, 200, self::person(self::OTHER));
        $this->api->answer('POST', self::SUSPENSION, 403, self::refusal('reauthenticationNeeded', 'Prove it is you first.'));
        $this->api->always('POST', '/api/v1/frontendReauthentications', 200, self::begun($ways, $passwordInUse, $passkeyOptions, $elsewhere, $expiresIn));
    }

    /**
     * A reauthentication begun, as the API answers it.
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
        return ['id' => self::REAUTHENTICATION, 'etag' => '"r1a966d7ddb75827aa2aafa80944089e2"', 'action' => self::WORDS, 'records' => [], 'ways' => $ways, 'passwordInUse' => $passwordInUse, 'passkeyOptions' => $passkeyOptions, 'elsewhere' => $elsewhere, 'expiresAt' => self::at($expiresIn)];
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
        return [Reauthentications::STATE_FIELD => $state, Reauthentications::WAY_FIELD => $way, Reauthentications::ANSWER_FIELD => $answer];
    }

    /**
     * The state of the dialog kept for the next page.
     */
    private function drawnState(): string
    {
        $dialog = session(Reauthentications::DIALOG_KEY);
        $this->assertIsArray($dialog, 'A dialog is kept for the page.');
        $this->assertIsString($dialog['state']);

        return $dialog['state'];
    }

    /**
     * The reauthentication's emailed link, opened in this browser by the person signed in.
     */
    private function linkLanded(): void
    {
        $this->withSession([ReauthenticationLinks::LANDING_KEY => (new LinkLanding(LandingOutcome::Opened, self::ME, self::REAUTHENTICATION, self::WORDS))->toArray()]);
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
        $this->assertSame(1, preg_match('/name="'.Reauthentications::STATE_FIELD.'" value="([A-Za-z0-9_-]{32})"/', $html, $found), 'The dialog carries the state.');

        return $found[1] ?? '';
    }
}
