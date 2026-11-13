<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Services\Admin\FreshProofs;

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
            ->assertSessionHas('adminDone');
        $this->post('/admin/people/'.self::OTHER.'/suspension', [FreshProofs::STATE_FIELD => $state])->assertNotFound();
        $this->assertSame(['reason' => 'Left the door propped open.'], $this->api->callsTo('PUT', self::SUSPENSION)[1]['body']);
    }

    public function test_the_session_id_is_replaced_when_the_browser_comes_back(): void
    {
        $this->holding();
        $this->app->make('session.store')->setId(str_repeat('a', 40));
        $this->app->make('session.store')->put(FreshProofs::SESSION_KEY, ['someState' => ['operationId' => 'reinstatePerson', 'method' => 'POST', 'path' => '/admin/people/'.self::OTHER.'/reinstatement', 'input' => [], 'proofAddress' => self::PROOF_PAGE]]);

        $this->get('/freshProof/return?state=someState')->assertOk()->assertSee('action="/admin/people/'.self::OTHER.'/reinstatement"', false);

        $this->assertNotSame(str_repeat('a', 40), $this->app->make('session.store')->getId());
    }

    public function test_a_proof_the_api_will_not_ask_for_is_its_refusal_beside_the_form(): void
    {
        $this->holding(PermissionKey::MembersPersonSuspend);
        $this->api->answer('DELETE', self::SUSPENSION, 403, self::refusal('freshProofNeeded', 'Prove it is you first.'));
        $this->api->answer('POST', '/api/v1/freshProofRequests', 422, self::refusal('returnAddressRefused', 'This is not an address the client registered.', ['returnAddress' => 'This is not an address the client registered.']));

        $this->post('/admin/people/'.self::OTHER.'/reinstatement')
            ->assertRedirect('http://localhost/admin/people/'.self::OTHER)
            ->assertSessionHas('adminRefusal.code', 'returnAddressRefused')
            ->assertSessionHas('adminRefusal.form', 'reinstate');
    }

    public function test_an_action_that_needs_no_proof_never_asks_for_one(): void
    {
        $this->holding(PermissionKey::MembersPersonCorrect);
        $this->api->answer('PUT', '/api/v1/people/'.self::OTHER.'/name', 403, self::refusal('freshProofNeeded', 'Prove it is you first.'));

        $this->post('/admin/people/'.self::OTHER.'/name', ['name' => 'A Name'])->assertSessionHas('adminRefusal.code', 'freshProofNeeded');

        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/freshProofRequests'));
    }
}
