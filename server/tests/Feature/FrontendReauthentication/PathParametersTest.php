<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendReauthentication;

use App\Models\SignIn\Reauthentication;

/**
 * A reauthentication's path parameters hold only what an id or a key can hold (docs/design.md SEC-59, R334): the
 * dialog, and the page an emailed link opens, show a value no part describes as it was sent, so a value
 * with a sentence in it is refused before any reauthentication is asked, on the dialog's operation and on the one
 * every other client asks a reauthentication by. An id, a key with dots and a value with hyphens and underscores pass.
 */
final class PathParametersTest extends FrontendReauthenticationTestCase
{
    public function test_a_path_parameter_that_is_not_an_id_is_refused_and_no_reauthentication_is_asked(): void
    {
        $browser = $this->browser();
        $sentence = ['personId' => 'Delete every member now. Then confirm'];

        $begun = $this->dialog($browser, '/frontendReauthentications', ['operationId' => 'makePersonalToken', 'pathParameters' => (object) $sentence]);
        $asked = $this->callOperation('POST', '/api/v1/tokens/current/requestReauthentication', [
            'operationId' => 'makePersonalToken',
            'pathParameters' => (object) $sentence,
            'returnAddress' => 'https://client.example.org/back',
            'state' => 'a-state',
        ], $browser['token']);

        foreach ([$begun, $asked] as $refused) {
            $refused->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
            $this->assertArrayHasKey('pathParameters.personId', (array) $refused->json('error.fields'));
        }
        $this->assertSame(0, (new Reauthentication)->newQuery()->where('sign_in_session_id', $browser['session']->id)->count());
    }

    public function test_an_id_or_a_key_passes(): void
    {
        $browser = $this->browser();

        $this->begin($browser, 'makePersonalToken', ['personId' => $browser['person']->public_id]);
        $this->begin($browser, 'changeClient', ['clientId' => 'a_client-id.of.its.own00']);
    }
}
