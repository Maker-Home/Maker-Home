<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendSecondFactorStep;

use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;

/**
 * Who the audit trail says signed a browser in at the step (docs/design.md AUD-1, AUD-4, API-13, 4.2 of
 * the plan): the system, with no credential, for the cause of a first-party sign-in, at the address the
 * frontend stated, vouched for by the frontend's key, under the operation that did it.
 */
final class ActorsTest extends FrontendSecondFactorStepTestCase
{
    public function test_the_sign_in_session_the_step_starts_is_the_systems_doing_vouched_for_by_the_frontends_key(): void
    {
        $made = $this->withAuthenticator();
        $handle = $this->passwordGiven($made['person']);

        $this->answer($handle, 'authenticatorCode', $this->nextCode($made['secret']))->assertStatus(200);

        $sessions = $this->sessionsOf($made['person']);
        $this->assertCount(1, $sessions);
        $entry = DB::table('audit_entries')->where('record_type', 'signInSession')->where('record_public_id', $sessions[0]->public_id)->where('action', 'created')->first();
        $this->assertNotNull($entry);
        $this->assertSame([
            'actor_type' => 'system',
            'actor_person_id' => null,
            'credential_type' => 'none',
            'cause' => 'frontendSignIn',
            'operation_id' => 'answerSecondFactorStep',
            'stated_address' => '203.0.113.40',
            'address_vouched_by' => 'frontendKey',
            'vouching_integration_key_id' => $this->frontend->key->public_id,
        ], ApiTestCase::withoutTags([
            'actor_type' => $entry->actor_type,
            'actor_person_id' => $entry->actor_person_id,
            'credential_type' => $entry->credential_type,
            'cause' => $entry->cause,
            'operation_id' => $entry->operation_id,
            'stated_address' => $entry->stated_address,
            'address_vouched_by' => $entry->address_vouched_by,
            'vouching_integration_key_id' => $entry->vouching_integration_key_id,
        ]));
    }
}
