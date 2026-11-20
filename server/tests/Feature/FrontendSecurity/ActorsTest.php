<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendSecurity;

use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;

/**
 * Who the audit trail says changed a password through the frontend (docs/design.md AUD-1, API-13): the
 * person whose token came with the call, never the system or the frontend's key, in the sign-in session
 * the token names, with the address the frontend stated, vouched for by the frontend's key, and the
 * operation by its id.
 */
final class ActorsTest extends FrontendSecurityTestCase
{
    public function test_a_password_changed_through_the_frontend_is_the_persons_doing_vouched_for_by_the_frontends_key(): void
    {
        $browser = $this->throughFrontend();
        $this->proven($browser['session'], 'changeOwnPassword', $browser['person']);

        $this->callOperation('PUT', $this->pathOf($browser['person'], 'password'), ['password' => 'a new password of several plain words'], $browser['headers'])->assertStatus(204);

        $entry = DB::table('audit_entries')->where('record_table', 'passwords')->where('operation_id', 'changeOwnPassword')
            ->where('actor_person_id', $browser['person']->public_id)->orderByDesc('sequence')->first();
        $this->assertNotNull($entry, 'The change of the password is on the audit trail.');
        $this->assertSame([
            'actor_type' => 'person',
            'actor_person_id' => $browser['person']->public_id,
            'actor_integration_key_id' => null,
            'cause' => null,
            'stated_address' => '203.0.113.40',
            'address_vouched_by' => 'frontendKey',
            'vouching_integration_key_id' => $this->frontend->key->public_id,
            'sign_in_session_id' => $browser['session']->public_id,
        ], ApiTestCase::withoutTags([
            'actor_type' => $entry->actor_type,
            'actor_person_id' => $entry->actor_person_id,
            'actor_integration_key_id' => $entry->actor_integration_key_id,
            'cause' => $entry->cause,
            'stated_address' => $entry->stated_address,
            'address_vouched_by' => $entry->address_vouched_by,
            'vouching_integration_key_id' => $entry->vouching_integration_key_id,
            'sign_in_session_id' => $entry->sign_in_session_id,
        ]));
    }
}
