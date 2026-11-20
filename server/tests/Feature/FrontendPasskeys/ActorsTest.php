<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendPasskeys;

use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;
use Tests\Support\SecondFactor\SoftwareAuthenticator;

/**
 * Who the audit trail says acted (docs/design.md AUD-1, API-13): a passkey registered and removed through
 * a first-party frontend is the person's own doing, with the address the frontend stated and its marked
 * key as what vouched for it, never the system's.
 */
final class ActorsTest extends FrontendPasskeysTestCase
{
    public function test_a_passkey_registered_and_removed_through_a_frontend_is_the_persons_doing_vouched_by_its_key(): void
    {
        $browser = $this->signedInBrowser();
        $registered = $this->registerThrough($browser, new SoftwareAuthenticator($this->frontend->origin));
        $passkeyId = (string) $registered->json('passkey.id');

        $this->callOperation('DELETE', $this->passkeysPath($browser['person'], $passkeyId), headers: $browser['headers'])->assertStatus(204);

        $entries = DB::table('audit_entries')->where('record_public_id', $passkeyId)->orderBy('sequence')
            ->get(['action', 'actor_type', 'actor_person_id', 'operation_id', 'stated_address', 'address_vouched_by', 'vouching_integration_key_id'])
            ->map(static fn (object $row): array => (array) $row)->all();
        $by = ['actor_type' => 'person', 'actor_person_id' => $browser['person']->public_id];
        $vouched = ['stated_address' => '203.0.113.40', 'address_vouched_by' => 'frontendKey', 'vouching_integration_key_id' => $this->frontend->key->public_id];
        $this->assertSame([
            ['action' => 'created', ...$by, 'operation_id' => 'registerPasskey', ...$vouched],
            ['action' => 'deleted', ...$by, 'operation_id' => 'removePasskey', ...$vouched],
        ], ApiTestCase::withoutTags($entries));
    }
}
