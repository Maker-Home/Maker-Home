<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendSecondFactorAgain;

use Illuminate\Support\Facades\DB;

/**
 * Who the audit trail says gave the second factor again on a first-party frontend (docs/design.md
 * API-13, SEC-21, LOG-1): the person the token names, never the system, with the address the frontend
 * stated and the marked key that vouched for it, though the operation keeps its own transactions.
 */
final class ActorsTest extends AgainTestCase
{
    public function test_the_factor_given_again_is_written_as_the_persons_doing_vouched_for_by_the_frontends_key(): void
    {
        $browser = $this->signedInWithApp(roleHolder: true);
        $this->idleUntilPowersPause();
        $before = (int) DB::table('audit_entries')->max('id');

        $this->give($browser, ['way' => 'authenticatorCode', 'answer' => $this->nextCode($browser['secret'])])->assertStatus(204);

        $entries = DB::table('audit_entries')->where('id', '>', $before)->where('operation_id', 'giveSecondFactorAgain')->get();
        $this->assertNotEmpty($entries, 'The reauthentication is on the trail.');
        foreach ($entries as $entry) {
            $this->assertSame('person', $entry->actor_type);
            $this->assertSame($browser['person']->public_id, $entry->actor_person_id);
            $this->assertSame('203.0.113.40', $entry->stated_address);
            $this->assertSame($this->frontend->key->public_id, $entry->vouching_integration_key_id);
        }
    }
}
