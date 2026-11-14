<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Services\Admin\AdminFeedback;
use App\Services\Admin\FreshProofs;
use App\Support\FrontendWiring;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Admin\ContractAnswers as A;

/**
 * A call refused because the role's powers have lapsed (`secondFactorNeeded`, docs/design.md SEC-21,
 * R127): the page or the form is kept, the person goes to the server's own address for the second
 * factor and comes back to the frontend's one return address, and the page is opened again or the form
 * offered to finish. A call still refused so straight after is shown as refused, with the way to sign
 * out and in again, and never sent round again. A refusal after a fresh proof goes back to the form's
 * own page with the API's words and what was typed (ADM-2).
 */
final class SecondFactorAgainTest extends AdminScreenTestCase
{
    private const string LAPSED = 'Your role\'s powers have lapsed. Give your second factor again.';

    /** @var array<string, mixed> A role as the form sends it. */
    private const array ROLE = [
        'name' => 'Helpers',
        'levels' => ['members' => 'view', 'money' => 'none', 'events' => 'work', 'certifications' => 'none', 'access' => 'none', 'messages' => 'none', 'reports' => 'view', 'system' => 'none'],
    ];

    public function test_a_form_refused_for_the_second_factor_goes_to_the_servers_address_and_is_finished_on_the_way_back(): void
    {
        $this->signInHolding(['system.role.view', 'system.globalAdmin']);
        $this->api->answer('POST', '/api/v1/roles', 403, A::refusal('secondFactorNeeded', self::LAPSED));
        $this->api->answer('POST', '/api/v1/roles', 403, A::refusal('freshProofNeeded', 'Prove it is you first.'));
        $this->api->answer('POST', '/api/v1/freshProofRequests', 201, A::freshProofRequest('https://server.mh.test/signIn/freshProof/theProof'));
        $this->api->answer('POST', '/api/v1/roles', 201, A::role('helpers', 'Helpers'));

        $first = $this->from('/admin/roles/new')->post('/admin/roles', self::ROLE);

        $state = $this->stateOf($first);
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/freshProofRequests'), 'No fresh proof is asked of the API for the second factor.');
        $wiring = $this->app->make(FrontendWiring::class);
        // Exactly the three fields the server's address takes, and nothing else, which it refuses; its state is 16 to 256 characters.
        $server = 'https://signin.mh.test/signIn/secondFactor/again?client='.rawurlencode($wiring->clientId()).'&returnAddress='.rawurlencode('http://localhost/freshProof/return').'&state='.$state;
        $this->assertTrue(strlen($state) >= 16 && strlen($state) <= 256, 'The state is as long as the server takes.');
        $this->get('/freshProof/prove?state='.$state)->assertOk()->assertSee('data-kind="secondFactor"', false)
            ->assertSee('Give your second factor')->assertSee('href="'.e($server).'"', false);

        $finish = $this->get('/freshProof/return?state='.$state);
        $finish->assertOk()->assertSee('Your second factor was given')->assertSee('data-mh-send-once', false)->assertSee('/assets/sendOnce.js?v=', false);
        $finish->assertDontSee('value="Helpers"', false);
        self::assertAdminPage($finish);

        $proofTrip = $this->from('/freshProof/return?state='.$state)->post('/admin/roles', [FreshProofs::STATE_FIELD => $state]);

        // createRole declares a fresh proof, which the API asks for once the second factor is given.
        $asked = $this->api->callsTo('POST', '/api/v1/freshProofRequests');
        $this->assertCount(1, $asked);
        $this->assertIsArray($asked[0]['body']);
        $this->assertSame('createRole', $asked[0]['body']['operationId']);
        $proofState = $asked[0]['body']['state'];
        $this->assertIsString($proofState);
        $proofTrip->assertRedirect('http://localhost/freshProof/prove?state='.$proofState);
        $this->get('/freshProof/return?state='.$proofState)->assertOk()->assertSee('data-testid="finishAction"', false);

        $again = $this->from('/freshProof/return?state='.$proofState)->post('/admin/roles', [FreshProofs::STATE_FIELD => $proofState]);

        $again->assertRedirect('/admin/roles/'.A::id('helpers'))->assertSessionHas(AdminFeedback::DONE, 'The role was made.');
        $sent = $this->api->callsTo('POST', '/api/v1/roles');
        $this->assertCount(3, $sent);
        $this->assertEquals($sent[0]['body'], $sent[2]['body'], 'The form is sent again as it was typed.');
    }

    public function test_five_refused_pages_while_powers_are_lapsed_keep_one_page_and_leave_a_waiting_form_in_place(): void
    {
        $this->signInHolding(['system.role.view', 'system.globalAdmin']);
        $this->api->answer('POST', '/api/v1/roles', 403, A::refusal('secondFactorNeeded', self::LAPSED));
        foreach (range(1, FreshProofs::MOST_WAITING + 1) as $view) {
            $this->api->answer('GET', '/api/v1/roles', 403, A::refusal('secondFactorNeeded', self::LAPSED));
        }
        $formState = $this->stateOf($this->from('/admin/roles/new')->post('/admin/roles', self::ROLE));

        foreach (range(1, FreshProofs::MOST_WAITING + 1) as $view) {
            $this->get('/admin/roles?cursor=page'.$view)->assertSee('data-testid="secondFactorAgain"', false);
        }

        $waiting = session(FreshProofs::SESSION_KEY);
        $this->assertIsArray($waiting);
        $this->assertArrayHasKey($formState, $waiting, 'The form typed and left for the second factor still waits.');
        $this->assertCount(2, $waiting, 'One page waits beside the form, the newest.');
        $this->get('/freshProof/return?state='.$formState)->assertOk()->assertSee('Your second factor was given');
    }

    public function test_a_form_still_refused_for_the_second_factor_after_the_round_trip_is_shown_refused_and_not_sent_round_again(): void
    {
        $this->signInHolding(['system.role.view', 'system.globalAdmin']);
        $this->api->answer('POST', '/api/v1/roles', 403, A::refusal('secondFactorNeeded', self::LAPSED));
        $this->api->answer('GET', '/api/v1/permissions', 200, A::list(A::catalogue()));
        $state = $this->stateOf($this->from('/admin/roles/new')->post('/admin/roles', self::ROLE));
        $this->get('/freshProof/return?state='.$state)->assertOk();

        $again = $this->from('/freshProof/return?state='.$state)->post('/admin/roles', [FreshProofs::STATE_FIELD => $state]);

        $again->assertRedirect('/admin/roles/new');
        $this->assertEmpty(session(FreshProofs::SESSION_KEY), 'Nothing is kept to go round again.');
        $page = $this->get('/admin/roles/new');
        self::assertAdminPage($page);
        $page->assertSee(self::LAPSED)->assertSee('data-code="secondFactorNeeded"', false)->assertSee('Sign out and sign in again');
        $page->assertDontSee('data-testid="secondFactorAgain"', false);
        $page->assertSee('value="Helpers"', false);
        $this->assertCount(2, $this->api->callsTo('POST', '/api/v1/roles'));
    }

    public function test_a_page_refused_for_the_second_factor_leads_to_it_and_is_opened_again_on_the_way_back(): void
    {
        $this->signInHolding(['system.role.view']);
        $this->api->answer('GET', '/api/v1/roles', 403, A::refusal('secondFactorNeeded', self::LAPSED));
        $this->api->answer('GET', '/api/v1/roles', 200, A::list([A::role('helpers', 'Helpers')]));

        $refused = $this->get('/admin/roles?cursor=secondPage');

        self::assertAdminPage($refused, 403);
        $refused->assertSee(self::LAPSED)->assertSee('data-testid="secondFactorAgain"', false)->assertSee('Sign-in and security');
        preg_match('#href="http://localhost/freshProof/prove\?state=([A-Za-z0-9_-]+)"#', (string) $refused->getContent(), $found);
        $state = $found[1] ?? self::fail('The address carries a state.');
        $this->get('/freshProof/prove?state='.$state)->assertOk()->assertSee('data-kind="secondFactor"', false);

        $this->get('/freshProof/return?state='.$state)->assertRedirect('/admin/roles?cursor=secondPage');
        $this->get('/admin/roles?cursor=secondPage')->assertOk()->assertSee('Helpers');
    }

    public function test_a_page_still_refused_straight_after_the_round_trip_offers_signing_in_again_and_not_another_trip(): void
    {
        $this->signInHolding(['system.role.view']);
        $this->api->answer('GET', '/api/v1/roles', 403, A::refusal('secondFactorNeeded', self::LAPSED));
        $refused = $this->get('/admin/roles');
        preg_match('#/freshProof/prove\?state=([A-Za-z0-9_-]+)"#', (string) $refused->getContent(), $found);
        $state = $found[1] ?? self::fail('The address carries a state.');
        $this->get('/freshProof/return?state='.$state)->assertRedirect('/admin/roles');

        $again = $this->get('/admin/roles');

        self::assertAdminPage($again, 403);
        $again->assertSee('Sign out and sign in again')->assertDontSee('data-testid="secondFactorAgain"', false);
        $this->assertEmpty(session(FreshProofs::SESSION_KEY));
    }

    public function test_a_refusal_after_a_fresh_proof_goes_back_to_the_forms_own_page_with_the_apis_words_and_what_was_typed(): void
    {
        $this->signInHolding(['system.role.view', 'system.globalAdmin']);
        $this->api->answer('GET', '/api/v1/permissions', 200, A::list(A::catalogue()));

        $again = $this->sendThroughFreshProof('POST', '/api/v1/roles', 409, A::refusal('roleNameTaken', 'Another role already has this name.', ['name' => 'Another role already has this name.']), '/admin/roles/new', 'POST', '/admin/roles', self::ROLE, 'createRole', []);

        $again->assertRedirect('/admin/roles/new');
        $page = $this->get('/admin/roles/new');
        self::assertAdminPage($page);
        $page->assertSee('data-code="roleNameTaken"', false)->assertSee('Another role already has this name.')->assertSee('value="Helpers"', false);
        $page->assertDontSee('Nothing to finish');
        $this->assertMatchesRegularExpression('/<input[^>]*class="[^"]*is-invalid[^"]*"[^>]*id="roleName"/', (string) $page->getContent());
    }

    /**
     * The state a form was kept under, from the frontend's page it was sent to.
     *
     * @param  TestResponse<Response>  $answer  The form's answer.
     */
    private function stateOf(TestResponse $answer): string
    {
        $answer->assertStatus(303);
        preg_match('#^http://localhost/freshProof/prove\?state=([A-Za-z0-9_-]{32})$#', (string) $answer->headers->get('Location'), $found);

        return $found[1] ?? self::fail('The address carries a state.');
    }
}
