<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Services\Admin\FreshProofs;
use App\Services\Admin\IntegrationScreenAnswers;
use App\Support\Api\ShownRefusal;

/**
 * The fresh proof's round trip as every admin screen uses it (App\Services\Admin\FreshProofs): a proof
 * counts only in the browser that asked, only until it runs out, and only once; and a page that cannot
 * be read answers with the status that fits its refusal.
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

    public function test_a_return_that_asks_for_a_new_sign_in_ends_this_one_drops_the_form_and_signs_in_again(): void
    {
        $this->holding(PermissionKey::SystemProviderManage);
        $this->api->answer('PUT', self::PROVIDER_PATH, 403, self::freshProofNeeded());
        $this->proofAddressAnswered();
        $this->put('/admin/providers/ProviderId000000000001/state', ['state' => 'off']);
        $state = $this->askedState();
        $this->api->answer('DELETE', '/api/v1/people/AdminPersonId000000001/signInSessions/SignInSessionId0000001', 204, null);

        $back = $this->get('/freshProof/return?state='.$state.'&error=signInNeeded');

        $back->assertStatus(303);
        $this->assertSame('/signIn?returnTo=%2F', (string) parse_url((string) $back->headers->get('Location'), PHP_URL_PATH).'?'.parse_url((string) $back->headers->get('Location'), PHP_URL_QUERY));
        $this->get('/admin')->assertRedirect();
        $this->assertCount(1, $this->api->callsTo('PUT', self::PROVIDER_PATH), 'Nothing was sent again.');
        $this->assertCount(1, $this->api->callsTo('DELETE', '/api/v1/people/AdminPersonId000000001/signInSessions/SignInSessionId0000001'), 'The frontend\'s sign-in was ended at the API.');
    }

    public function test_a_return_with_a_state_of_another_shape_is_not_found(): void
    {
        $this->holding();

        $this->get('/freshProof/return?state=../../admin')->assertNotFound();
        $this->get('/freshProof/return')->assertNotFound();
    }

    public function test_a_page_that_cannot_be_read_answers_with_the_status_of_its_refusal(): void
    {
        $statuses = [];
        foreach (['notFound', 'permissionMissing', 'secondFactorNeeded', 'overLimit', 'unavailable', 'unexpected', 'malformed', 'aCodeFromANewerServer'] as $code) {
            $statuses[$code] = IntegrationScreenAnswers::statusOf(new ShownRefusal($code, 'Words.'));
        }

        $this->assertSame(['notFound' => 404, 'permissionMissing' => 403, 'secondFactorNeeded' => 403, 'overLimit' => 429, 'unavailable' => 503, 'unexpected' => 502, 'malformed' => 400, 'aCodeFromANewerServer' => 400], $statuses);
    }
}
