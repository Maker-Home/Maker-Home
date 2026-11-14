<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Services\Admin\FreshProofs;
use App\Services\SignIn\SessionSignInStore;
use App\Support\SignIn\TokenGrant;

/**
 * An action the API says needs a fresh proof (docs/design.md SEC-59, SEC-19): the browser is sent to the
 * frontend's page that leads to the server's proof page for that operation and record, comes back to the
 * frontend's return address with the state, and finishes from a page that sends the form again, once.
 */
final class FreshProofTest extends AdminTestCase
{
    private const string SUSPENSION = '/api/v1/people/'.self::OTHER.'/suspension';

    private const string PROOF_PAGE = 'https://signin.mh.test/signIn/freshProof/ProofProofProofProof01';

    public function test_a_suspension_that_needs_a_proof_sends_the_browser_to_give_one_and_finishes_once(): void
    {
        $this->holding(PermissionKey::MembersPersonSuspend);
        $this->api->answer('PUT', self::SUSPENSION, 403, self::refusal('freshProofNeeded', 'Prove it is you first.'));
        $this->api->answer('POST', '/api/v1/freshProofRequests', 201, ['id' => 'ProofProofProofProof01', 'proofAddress' => self::PROOF_PAGE, 'expiresAt' => self::at('+10 minutes')]);
        $this->api->answer('PUT', self::SUSPENSION, 200, self::person(self::OTHER, ['suspended' => true]));

        $sent = $this->post('/admin/people/'.self::OTHER.'/suspension', ['reason' => 'Left the door propped open.'])->assertStatus(303);

        $asked = $this->api->callsTo('POST', '/api/v1/freshProofRequests')[0]['body'];
        $this->assertIsArray($asked);
        $state = $asked['state'];
        $this->assertIsString($state);
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{32}$/', $state);
        $this->assertSame([
            'operationId' => 'suspendPerson',
            'pathParameters' => ['personId' => self::OTHER],
            'returnAddress' => 'http://localhost/freshProof/return',
            'state' => $state,
        ], $asked);
        $sent->assertRedirect('http://localhost/freshProof/prove?state='.$state);
        $this->get('/freshProof/prove?state='.$state)->assertOk()->assertSee('href="'.self::PROOF_PAGE.'"', false);

        $finish = $this->get('/freshProof/return?state='.$state)->assertOk();
        $finish->assertSee('action="/admin/people/'.self::OTHER.'/suspension"', false);
        $finish->assertSee('name="'.FreshProofs::STATE_FIELD.'" value="'.$state.'"', false);
        $finish->assertDontSee('Left the door propped open.');
        self::assertEveryFormCarriesTheToken($finish);

        $this->get('/freshProof/return?state='.$state)->assertStatus(404)->assertSee('Nothing to finish');
        $this->post('/admin/people/'.self::OTHER.'/suspension', [FreshProofs::STATE_FIELD => $state])
            ->assertSessionHas('admin.done');
        $this->post('/admin/people/'.self::OTHER.'/suspension', [FreshProofs::STATE_FIELD => $state])->assertStatus(409)
            ->assertSee('data-testid="alreadySent"', false)->assertSee('cannot be shown again');
        $this->assertSame(['reason' => 'Left the door propped open.'], $this->api->callsTo('PUT', self::SUSPENSION)[1]['body']);
    }

    public function test_the_session_entry_from_before_the_proof_is_destroyed_when_the_browser_comes_back(): void
    {
        $this->holding();
        $oldId = str_repeat('a', 40);
        $store = $this->app->make('session.store');
        $store->setId($oldId);
        $store->start();
        $store->put(SessionSignInStore::GRANT, (new TokenGrant('access', 'refresh', time() + 600))->toArray());
        $store->put(FreshProofs::SESSION_KEY, ['someState' => ['operationId' => 'reinstatePerson', 'method' => 'POST', 'path' => '/admin/people/'.self::OTHER.'/reinstatement', 'input' => [], 'proofAddress' => self::PROOF_PAGE, 'personId' => self::ME]]);
        $store->save();
        $handler = $store->getHandler();
        $this->assertNotSame('', $handler->read($oldId));

        $this->withCookie('__Host-mhSession', $oldId)->get('/freshProof/return?state=someState')
            ->assertOk()->assertSee('action="/admin/people/'.self::OTHER.'/reinstatement"', false);

        $this->assertNotSame($oldId, $this->app->make('session.store')->getId());
        $this->assertSame('', $handler->read($oldId), 'The entry under the old id is gone from the store.');
        $this->flushSession();
        $this->withCookie('__Host-mhSession', $oldId)->get('/admin')->assertRedirectContains('/signIn?returnTo=');
    }

    public function test_a_suspension_refused_after_the_proof_goes_back_to_the_persons_page_with_the_apis_words_and_the_reason_typed(): void
    {
        $this->holding(PermissionKey::MembersPersonSuspend);
        $this->api->answer('PUT', self::SUSPENSION, 403, self::refusal('freshProofNeeded', 'Prove it is you first.'));
        $this->api->answer('POST', '/api/v1/freshProofRequests', 201, ['id' => 'ProofProofProofProof01', 'proofAddress' => self::PROOF_PAGE, 'expiresAt' => self::at('+10 minutes')]);
        $this->api->answer('PUT', self::SUSPENSION, 409, self::refusal('alreadySuspended', 'This person is already suspended.'));
        $this->from('/admin/people/'.self::OTHER)->post('/admin/people/'.self::OTHER.'/suspension', ['reason' => 'Left the door propped open.']);
        $state = $this->api->callsTo('POST', '/api/v1/freshProofRequests')[0]['body']['state'] ?? null;
        $this->assertIsString($state);
        $this->get('/freshProof/return?state='.$state)->assertOk();

        $again = $this->from('/freshProof/return?state='.$state)->post('/admin/people/'.self::OTHER.'/suspension', [FreshProofs::STATE_FIELD => $state]);

        $again->assertRedirect('http://localhost/admin/people/'.self::OTHER)
            ->assertSessionHas('admin.refusal.code', 'alreadySuspended')
            ->assertSessionHas('admin.refusal.message', 'This person is already suspended.')
            ->assertSessionHas('admin.refusal.form', 'suspend')
            ->assertSessionHasInput('reason', 'Left the door propped open.');
        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/freshProofRequests'), 'A refusal after the proof is shown, never sent round again.');
    }

    public function test_a_suspension_still_asking_for_a_proof_after_one_is_refused_and_not_sent_round_again(): void
    {
        $this->holding(PermissionKey::MembersPersonSuspend);
        $this->api->always('PUT', self::SUSPENSION, 403, self::refusal('freshProofNeeded', 'Prove it is you first.'));
        $this->api->answer('POST', '/api/v1/freshProofRequests', 201, ['id' => 'ProofProofProofProof01', 'proofAddress' => self::PROOF_PAGE, 'expiresAt' => self::at('+10 minutes')]);
        $this->post('/admin/people/'.self::OTHER.'/suspension', ['reason' => 'Left the door propped open.']);
        $state = $this->api->callsTo('POST', '/api/v1/freshProofRequests')[0]['body']['state'] ?? null;
        $this->assertIsString($state);
        $this->get('/freshProof/return?state='.$state)->assertOk();

        $this->post('/admin/people/'.self::OTHER.'/suspension', [FreshProofs::STATE_FIELD => $state])
            ->assertRedirect('http://localhost/admin/people/'.self::OTHER)
            ->assertSessionHas('admin.refusal.code', 'freshProofNeeded');

        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/freshProofRequests'));
    }

    public function test_a_suspension_refused_for_the_second_factor_and_then_for_a_fresh_proof_goes_round_for_each_once_and_finishes(): void
    {
        $this->holding(PermissionKey::MembersPersonSuspend);
        $this->api->answer('PUT', self::SUSPENSION, 403, self::refusal('secondFactorNeeded', 'Give your second factor again.'));
        $this->api->answer('PUT', self::SUSPENSION, 403, self::refusal('freshProofNeeded', 'Prove it is you first.'));
        $this->api->answer('POST', '/api/v1/freshProofRequests', 201, ['id' => 'ProofProofProofProof01', 'proofAddress' => self::PROOF_PAGE, 'expiresAt' => self::at('+10 minutes')]);
        $this->api->answer('PUT', self::SUSPENSION, 200, self::person(self::OTHER, ['suspended' => true]));

        $sent = $this->from('/admin/people/'.self::OTHER)->post('/admin/people/'.self::OTHER.'/suspension', ['reason' => 'Left the door propped open.'])->assertStatus(303);

        preg_match('#/freshProof/prove\?state=([A-Za-z0-9_-]+)$#', (string) $sent->headers->get('Location'), $found);
        $factorState = $found[1] ?? self::fail('The address carries a state.');
        $this->get('/freshProof/prove?state='.$factorState)->assertOk()->assertSee('/signIn/secondFactor/again?client=', false);
        $this->get('/freshProof/return?state='.$factorState)->assertOk()->assertSee('Your second factor was given');
        $proofTrip = $this->from('/freshProof/return?state='.$factorState)->post('/admin/people/'.self::OTHER.'/suspension', [FreshProofs::STATE_FIELD => $factorState]);

        $asked = $this->api->callsTo('POST', '/api/v1/freshProofRequests');
        $this->assertCount(1, $asked, 'Once the second factor is given, the fresh proof the operation declares is asked for.');
        $this->assertIsArray($asked[0]['body']);
        $proofState = $asked[0]['body']['state'];
        $this->assertIsString($proofState);
        $this->assertSame(['operationId' => 'suspendPerson', 'pathParameters' => ['personId' => self::OTHER], 'returnAddress' => 'http://localhost/freshProof/return', 'state' => $proofState], $asked[0]['body']);
        $proofTrip->assertRedirect('http://localhost/freshProof/prove?state='.$proofState);
        $this->get('/freshProof/prove?state='.$proofState)->assertOk()->assertSee('href="'.self::PROOF_PAGE.'"', false);
        $this->get('/freshProof/return?state='.$proofState)->assertOk()->assertSee('data-testid="finishAction"', false);
        $this->assertSame('/admin/people/'.self::OTHER, session(FreshProofs::OFFERED_KEY.'.'.$proofState.'.from'), 'A refusal of the last sending still goes back to the form\'s own page.');

        $this->post('/admin/people/'.self::OTHER.'/suspension', [FreshProofs::STATE_FIELD => $proofState])->assertSessionHas('admin.done');

        $sendings = $this->api->callsTo('PUT', self::SUSPENSION);
        $this->assertCount(3, $sendings);
        $this->assertSame(['reason' => 'Left the door propped open.'], $sendings[2]['body']);
        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/freshProofRequests'));
    }

    public function test_a_suspension_refused_for_the_second_factor_again_after_both_trips_is_shown_refused_and_sent_round_no_more(): void
    {
        $this->holding(PermissionKey::MembersPersonSuspend);
        $this->api->answer('PUT', self::SUSPENSION, 403, self::refusal('secondFactorNeeded', 'Give your second factor again.'));
        $this->api->answer('PUT', self::SUSPENSION, 403, self::refusal('freshProofNeeded', 'Prove it is you first.'));
        $this->api->answer('POST', '/api/v1/freshProofRequests', 201, ['id' => 'ProofProofProofProof01', 'proofAddress' => self::PROOF_PAGE, 'expiresAt' => self::at('+10 minutes')]);
        $this->api->answer('PUT', self::SUSPENSION, 403, self::refusal('secondFactorNeeded', 'Give your second factor again.'));

        $sent = $this->from('/admin/people/'.self::OTHER)->post('/admin/people/'.self::OTHER.'/suspension', ['reason' => 'Left the door propped open.']);
        preg_match('#/freshProof/prove\?state=([A-Za-z0-9_-]+)$#', (string) $sent->headers->get('Location'), $found);
        $factorState = $found[1] ?? self::fail('The address carries a state.');
        $this->get('/freshProof/return?state='.$factorState)->assertOk();
        $this->post('/admin/people/'.self::OTHER.'/suspension', [FreshProofs::STATE_FIELD => $factorState])->assertStatus(303);
        $proofState = $this->api->callsTo('POST', '/api/v1/freshProofRequests')[0]['body']['state'] ?? null;
        $this->assertIsString($proofState);
        $this->get('/freshProof/return?state='.$proofState)->assertOk();

        $this->post('/admin/people/'.self::OTHER.'/suspension', [FreshProofs::STATE_FIELD => $proofState])
            ->assertRedirect('http://localhost/admin/people/'.self::OTHER)
            ->assertSessionHas('admin.refusal.code', 'secondFactorNeeded');

        $this->assertEmpty(session(FreshProofs::SESSION_KEY), 'Nothing is kept to go round a third time.');
        $this->assertCount(3, $this->api->callsTo('PUT', self::SUSPENSION));
    }

    public function test_a_form_whose_proof_has_run_out_is_gone_from_the_session_store_and_not_only_unanswered(): void
    {
        $this->holding(PermissionKey::MembersPersonSuspend);
        $this->api->answer('PUT', self::SUSPENSION, 403, self::refusal('freshProofNeeded', 'Prove it is you first.'));
        $this->api->answer('POST', '/api/v1/freshProofRequests', 201, ['id' => 'ProofProofProofProof01', 'proofAddress' => self::PROOF_PAGE, 'expiresAt' => self::at('+10 minutes')]);
        $this->post('/admin/people/'.self::OTHER.'/suspension', ['reason' => 'A reason with a secret in it.']);
        $this->assertCount(1, (array) session(FreshProofs::SESSION_KEY));

        $this->travel(11)->minutes();
        $this->get('/freshProof/prove?state=anyOtherState')->assertNotFound();

        $this->assertSame([], session(FreshProofs::SESSION_KEY), 'The run-out form, and what was typed in it, is dropped from the store.');
        $this->assertStringNotContainsString('A reason with a secret in it.', (string) json_encode($this->app->make('session.store')->all()));
    }

    public function test_a_proof_the_api_will_not_ask_for_is_its_refusal_beside_the_form(): void
    {
        $this->holding(PermissionKey::MembersPersonSuspend);
        $this->api->answer('DELETE', self::SUSPENSION, 403, self::refusal('freshProofNeeded', 'Prove it is you first.'));
        $this->api->answer('POST', '/api/v1/freshProofRequests', 422, self::refusal('returnAddressRefused', 'This is not an address the client registered.', ['returnAddress' => 'This is not an address the client registered.']));

        $this->post('/admin/people/'.self::OTHER.'/reinstatement')
            ->assertRedirect('http://localhost/admin/people/'.self::OTHER)
            ->assertSessionHas('admin.refusal.code', 'returnAddressRefused')
            ->assertSessionHas('admin.refusal.form', 'reinstate');
    }

    public function test_an_action_that_needs_no_proof_never_asks_for_one(): void
    {
        $this->holding(PermissionKey::MembersPersonCorrect);
        $this->api->answerOutsideTheContract('PUT', '/api/v1/people/'.self::OTHER.'/name', 403, self::refusal('freshProofNeeded', 'Prove it is you first.'));

        $this->post('/admin/people/'.self::OTHER.'/name', ['name' => 'A Name'])->assertSessionHas('admin.refusal.code', 'freshProofNeeded');

        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/freshProofRequests'));
    }
}
