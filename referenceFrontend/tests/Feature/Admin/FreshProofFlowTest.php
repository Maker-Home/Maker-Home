<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Services\Admin\FreshProofs;
use App\Services\SignIn\SessionSignInStore;
use App\Support\SignIn\TokenGrant;

/**
 * The fresh proof's round trip as every admin screen uses it (App\Services\Admin\FreshProofs): a proof
 * counts only in the browser that asked, only until it runs out, and only once; and a form whose proof
 * the server could not give, because the browser was not signed in there, is kept across a new sign-in
 * for the same person.
 */
final class FreshProofFlowTest extends IntegrationScreenTestCase
{
    private const string PROVIDER_PATH = '/api/v1/providers/ProviderId000000000001/state';

    public function test_a_proof_that_has_run_out_is_not_found_and_finishes_nothing(): void
    {
        $this->holding(PermissionKey::SystemProviderManage);
        $this->api->answer('PUT', self::PROVIDER_PATH, 403, self::freshProofNeeded());
        $this->proofAddressAnswered();
        $this->put('/admin/providers/ProviderId000000000001/state', ['state' => 'off']);
        $state = $this->askedState();

        $this->travel(11)->minutes();

        $this->get('/freshProof/return?state='.$state)->assertNotFound();
        $this->put('/admin/providers/ProviderId000000000001/state', [FreshProofs::STATE_FIELD => $state])->assertNotFound();
        $this->assertCount(1, $this->api->callsTo('PUT', self::PROVIDER_PATH));
    }

    public function test_a_form_sent_again_before_the_proof_was_given_finishes_nothing(): void
    {
        $this->holding(PermissionKey::SystemProviderManage);
        $this->api->answer('PUT', self::PROVIDER_PATH, 403, self::freshProofNeeded());
        $this->proofAddressAnswered();
        $this->put('/admin/providers/ProviderId000000000001/state', ['state' => 'off']);

        $this->put('/admin/providers/ProviderId000000000001/state', [FreshProofs::STATE_FIELD => $this->askedState()])
            ->assertNotFound();
        $this->assertCount(1, $this->api->callsTo('PUT', self::PROVIDER_PATH));
    }

    public function test_a_return_that_asks_for_a_new_sign_in_ends_this_one_keeps_the_form_and_asks_a_new_proof_once_the_person_is_back(): void
    {
        $this->holding(PermissionKey::SystemProviderManage);
        $this->api->answer('PUT', self::PROVIDER_PATH, 403, self::freshProofNeeded());
        $this->proofAddressAnswered();
        $this->put('/admin/providers/ProviderId000000000001/state', ['state' => 'off']);
        $state = $this->askedState();
        $this->api->answer('DELETE', '/api/v1/people/AdminPersonId000000001/signInSessions/SignInSessionId0000001', 204, null);

        $back = $this->get('/freshProof/return?state='.$state.'&error=signInNeeded');

        $back->assertStatus(303);
        $this->assertSame('/signIn?returnTo=%2FfreshProof%2Fagain', (string) parse_url((string) $back->headers->get('Location'), PHP_URL_PATH).'?'.parse_url((string) $back->headers->get('Location'), PHP_URL_QUERY));
        $this->get('/admin')->assertRedirect();
        $this->assertCount(1, $this->api->callsTo('PUT', self::PROVIDER_PATH), 'Nothing was sent again.');
        $this->assertCount(1, $this->api->callsTo('DELETE', '/api/v1/people/AdminPersonId000000001/signInSessions/SignInSessionId0000001'), 'The frontend\'s sign-in was ended at the API.');

        $this->withSession([SessionSignInStore::GRANT => (new TokenGrant('newToken', 'newRenewal', time() + 600))->toArray()]);
        $this->proofAddressAnswered();
        $again = $this->get('/freshProof/again');

        $newState = $this->askedState();
        $this->assertNotSame($state, $newState);
        $again->assertRedirect('http://localhost/freshProof/prove?state='.$newState);
        $asked = $this->api->callsTo('POST', '/api/v1/freshProofRequests');
        $this->assertSame(['operationId' => 'changeProviderState', 'pathParameters' => ['providerId' => 'ProviderId000000000001']], array_intersect_key((array) $asked[count($asked) - 1]['body'], ['operationId' => 1, 'pathParameters' => 1]));
        $this->sendAgainAfterTheProof('PUT', '/admin/providers/ProviderId000000000001/state');
        $this->assertSame(['state' => 'off'], $this->api->callsTo('PUT', self::PROVIDER_PATH)[1]['body'], 'The form is sent as it was typed before the new sign-in.');
        $this->get('/freshProof/again')->assertNotFound();
    }

    public function test_a_form_kept_across_a_new_sign_in_is_offered_to_nobody_but_the_person_who_sent_it(): void
    {
        $this->holding(PermissionKey::SystemProviderManage);
        $this->api->answer('PUT', self::PROVIDER_PATH, 403, self::freshProofNeeded());
        $this->proofAddressAnswered();
        $this->put('/admin/providers/ProviderId000000000001/state', ['state' => 'off']);
        $this->api->answer('DELETE', '/api/v1/people/AdminPersonId000000001/signInSessions/SignInSessionId0000001', 204, null);
        $this->get('/freshProof/return?state='.$this->askedState().'&error=signInNeeded')->assertStatus(303);

        $this->withSession([SessionSignInStore::GRANT => (new TokenGrant('anotherToken', 'anotherRenewal', time() + 600))->toArray()]);
        $this->api->always('GET', '/api/v1/tokens/current', 200, [
            'personId' => 'SomeoneElseEntirely001', 'clientId' => 'FrontendClientId000001', 'personalTokenId' => null, 'scope' => 'everything',
            'issuedAt' => self::at('-1 minute'), 'expiresAt' => self::at('+9 minutes'), 'signInSessionId' => 'SignInSessionId0000002',
            'factors' => [], 'rolePowersLive' => true, 'rolePowersUntil' => null,
        ]);
        $this->api->always('GET', '/api/v1/people/SomeoneElseEntirely001/permissions', 200, ['items' => [], 'nextCursor' => null]);
        $this->app->forgetScopedInstances();

        $this->get('/freshProof/again')->assertNotFound()->assertSee('Nothing to finish');
        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/freshProofRequests'));
    }

    public function test_a_refusal_after_the_proof_goes_back_to_the_forms_page_in_the_apis_words_and_is_never_sent_round_again(): void
    {
        $this->holding(PermissionKey::SystemProviderManage);
        $this->api->answer('PUT', self::PROVIDER_PATH, 403, self::freshProofNeeded());
        $this->proofAddressAnswered();
        $this->put('/admin/providers/ProviderId000000000001/state', ['state' => 'off']);
        $this->api->answer('PUT', self::PROVIDER_PATH, 409, self::refusal('stillDependedOn', 'This provider is in use and cannot be switched off.'));

        $again = $this->sendAgainAfterTheProof('PUT', '/admin/providers/ProviderId000000000001/state');

        $again->assertRedirect('http://localhost/admin/providers/ProviderId000000000001');
        $again->assertSessionHas('admin.refusal.code', 'stillDependedOn')->assertSessionHas('admin.refusal.message', 'This provider is in use and cannot be switched off.');
        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/freshProofRequests'));
    }

    public function test_a_return_with_a_state_of_another_shape_is_not_found(): void
    {
        $this->holding();

        $this->get('/freshProof/return?state=../../admin')->assertNotFound();
        $this->get('/freshProof/return')->assertNotFound();
    }
}
