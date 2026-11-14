<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendAuthenticators;

use Illuminate\Support\Facades\DB;

/**
 * Who the audit trail says acted (docs/design.md AUD-1, AUD-3, API-13): a change made through the tag is
 * the person's own doing, made with their token beside the frontend's key, for the app set up and for
 * the one removed, from the address the frontend stated, vouched for by its key.
 */
final class ActorsTest extends FrontendAuthenticatorsTestCase
{
    public function test_an_app_set_up_and_removed_through_the_frontend_is_recorded_as_the_persons_doing(): void
    {
        $as = $this->signedIn(secondFactor: false);
        $person = $as['person'];
        $begun = $this->as('POST', $this->of($person, 'authenticatorSetUps'), $as);
        $confirmed = $this->as('POST', $this->of($person, 'authenticators'), $as, ['setUpId' => $begun->json('setUpId'), 'name' => 'Phone', 'code' => $this->codeFor((string) $begun->json('secret'))]);
        $appId = (string) $confirmed->json('authenticator.id');
        $this->as('DELETE', $this->of($person, 'authenticators/'.$appId), $as)->assertStatus(204);

        foreach (['created' => 'confirmAuthenticatorSetUp', 'deleted' => 'removeAuthenticator'] as $action => $operationId) {
            $entry = DB::table('audit_entries')->where('record_public_id', $appId)->where('action', $action)->first();
            $this->assertNotNull($entry, "The app {$action} is recorded.");
            $this->assertSame(['person', $person->public_id, 'token', $operationId], [$entry->actor_kind, $entry->actor_person_id, $entry->credential_kind, $entry->operation_id]);
            $this->assertSame([$this->statedAddress(), $this->frontend->key->public_id], [$entry->stated_address, $entry->vouching_integration_key_id], 'The address is the one the frontend stated, vouched for by its key.');
        }
    }
}
