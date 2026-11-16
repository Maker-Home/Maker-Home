<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendSignIn;

use Illuminate\Support\Facades\DB;

/**
 * Who the audit trail says acted when a first-party frontend signs a browser in and out (docs/design.md
 * AUD-1, API-13): the system, with no credential of its own, for the cause `frontendSignIn`, with the
 * browser's address as the frontend stated it and the frontend's key as what vouched for it.
 */
final class ActorsTest extends FrontendSignInTestCase
{
    public function test_signing_in_and_out_is_the_systems_doing_vouched_for_by_the_frontends_key(): void
    {
        $signedIn = $this->signedIn();
        $this->signOut($signedIn['handle'])->assertStatus(204);

        foreach (['created', 'updated'] as $action) {
            $entry = DB::table('audit_entries')->where('record_type', 'signInSession')->where('record_public_id', $signedIn['session']->public_id)->where('action', $action)->orderByDesc('id')->first();
            $this->assertNotNull($entry, "The sign-in session was {$action}.");
            $this->assertSame('system', $entry->actor_type, $action);
            $this->assertSame('frontendSignIn', $entry->cause, $action);
            $this->assertSame($this->browserAddress, $entry->stated_address, $action);
            $this->assertSame($this->frontend->key->public_id, $entry->vouching_integration_key_id, $action);
            $this->assertSame('none', $entry->credential_type, $action);
            $this->assertSame('frontendKey', $entry->address_vouched_by, $action);
            $this->assertNull($entry->actor_person_id, $action);
        }
    }
}
