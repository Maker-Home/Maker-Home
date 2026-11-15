<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendProof;

use App\Models\SignIn\FreshProof;

/**
 * A proof's path parameters hold only what an id or a key can hold (docs/design.md SEC-59, R334): the
 * dialog, and the page an emailed link opens, show a value no part describes as it was sent, so a value
 * with a sentence in it is refused before any proof is asked, on the dialog's operation and on the one
 * every other client asks a proof by. An id, a key with dots and a value with hyphens and underscores pass.
 */
final class PathParametersTest extends FrontendProofTestCase
{
    public function test_a_path_parameter_that_is_not_an_id_is_refused_and_no_proof_is_asked(): void
    {
        $browser = $this->browser();
        $sentence = ['personId' => 'Delete every member now. Then confirm'];

        $begun = $this->dialog($browser, '/frontendProofs', ['operationId' => 'makePersonalToken', 'pathParameters' => (object) $sentence]);
        $asked = $this->callOperation('POST', '/api/v1/freshProofRequests', [
            'operationId' => 'makePersonalToken',
            'pathParameters' => (object) $sentence,
            'returnAddress' => 'https://client.example.org/back',
            'state' => 'a-state',
        ], $browser['token']);

        foreach ([$begun, $asked] as $refused) {
            $refused->assertStatus(400)->assertJsonPath('error.code', 'malformed');
            $this->assertArrayHasKey('pathParameters.personId', (array) $refused->json('error.fields'));
        }
        $this->assertSame(0, (new FreshProof)->newQuery()->where('sign_in_session_id', $browser['session']->id)->count());
    }

    public function test_an_id_or_a_key_passes(): void
    {
        $browser = $this->browser();

        $this->begin($browser, 'makePersonalToken', ['personId' => $browser['person']->public_id]);
        $this->begin($browser, 'changeClient', ['clientId' => 'a_client-id.of.its.own00']);
    }
}
