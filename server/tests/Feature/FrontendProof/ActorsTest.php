<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendProof;

use Illuminate\Support\Facades\DB;

/**
 * Who the audit trail says asked for and gave a fresh proof through a first-party frontend (docs/design.md
 * AUD-1, AUD-4, SEC-54): the person whose token came with the key, by the operation that wrote the entry,
 * with the address the frontend stated, vouched for by its key; never the system's doing.
 */
final class ActorsTest extends FrontendProofTestCase
{
    public function test_a_proof_asked_and_given_in_the_dialog_is_the_persons_doing_with_the_stated_address_the_key_vouched_for(): void
    {
        $browser = $this->browser();
        $proofId = (string) $this->begin($browser)->json('id');
        $this->dialog($browser, "/frontendProofs/{$proofId}/answers", ['way' => 'password', 'answer' => self::PASSWORD])->assertStatus(204);

        $entries = DB::table('audit_entries')->where('record_type', 'freshProof')->where('record_public_id', $proofId)->orderBy('sequence')->get();

        $this->assertSame(['created', 'updated'], $entries->pluck('action')->all());
        $this->assertSame(['beginFreshProof', 'giveFreshProof'], $entries->pluck('operation_id')->all());
        foreach ($entries as $entry) {
            $this->assertSame('person', $entry->actor_type);
            $this->assertSame($browser['person']->public_id, $entry->actor_person_id);
            $this->assertSame('203.0.113.40', $entry->stated_address);
            $this->assertSame('frontendKey', $entry->address_vouched_by);
            $this->assertSame($this->frontend->key->public_id, $entry->vouching_integration_key_id);
        }
    }
}
