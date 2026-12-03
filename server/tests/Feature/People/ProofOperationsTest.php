<?php

declare(strict_types=1);

namespace Tests\Feature\People;

use App\Enums\Catalogue\Permission;
use App\Models\People\Proof;
use Illuminate\Support\Facades\DB;

/**
 * The operations of a person's proofs for a lower price (docs/design.md MEM-23, SEC-10, PRM-10, AUD-1): an
 * admin who records proofs records one by its type and the day it runs out, as the one who recorded it now,
 * and the trail says so; a repeat with the same idempotency key answers the first; nobody records their
 * own, whatever they hold; a retired type and a day before today are refused. An admin ends one with a
 * reason, once. A person lists their own without who recorded or ended each, or why, and an admin who
 * reads proofs lists anyone's with them; another person's are answered as an id that names nobody.
 */
final class ProofOperationsTest extends ProofsTestCase
{
    public function test_an_admin_records_a_proof_as_the_one_who_recorded_it_now_and_the_trail_says_who(): void
    {
        $person = $this->person();
        $admin = $this->staff(self::RECORDER);
        $type = $this->proofType();

        $response = $this->callOperation('POST', $this->proofsOf($person), ['proofTypeId' => $type->public_id, 'runsOutOn' => $this->dayIn(90)], $this->signedIn($admin));

        $response->assertStatus(201)->assertJsonPath('personId', $person->public_id)->assertJsonPath('proofType.id', $type->public_id)
            ->assertJsonPath('proofType.name', $type->name)->assertJsonPath('runsOutOn', $this->dayIn(90))->assertJsonPath('holds', true)
            ->assertJsonPath('recordedBy.id', $admin->public_id)->assertJsonPath('endedAt', null);
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $stored = $this->stored(Proof::class)->where('public_id', $response->json('id'))->sole();
        $this->assertSame([$person->id, $type->id, $admin->id], [$stored->person_id, $stored->proof_type_id, $stored->recorded_by_person_id]);
        $entry = DB::table('audit_entries')->where('record_type', 'proof')->where('record_public_id', $stored->public_id)->sole();
        $this->assertSame([$admin->public_id, 'recordProof', 'created'], [$entry->actor_person_id, $entry->operation_id, $entry->action]);
    }

    public function test_nobody_records_their_own_proof_whatever_they_hold_and_a_key_never_its_makers(): void
    {
        $type = $this->proofType();
        $admin = $this->admin();
        $body = ['proofTypeId' => $type->public_id, 'runsOutOn' => $this->dayIn(30)];

        $this->callOperation('POST', $this->proofsOf($admin), $body, $this->signedIn($admin))->assertStatus(422)->assertJsonPath('error.code', 'ownRecord')
            ->assertJsonPath('error.message', 'You can\'t record your own proof. Another person records it.');
        $this->callOperation('POST', $this->proofsOf($admin), $body, $this->key([Permission::MembersPersonView, Permission::MembersProofCreate], $admin))
            ->assertStatus(422)->assertJsonPath('error.code', 'ownRecord');

        $this->assertSame(0, $this->stored(Proof::class)->where('person_id', $admin->id)->count());
    }

    public function test_a_key_given_the_permission_records_a_proof_that_names_the_key(): void
    {
        $person = $this->person();
        $type = $this->proofType();

        $this->callOperation('POST', $this->proofsOf($person), ['proofTypeId' => $type->public_id, 'runsOutOn' => $this->dayIn(30)], $this->key([Permission::MembersPersonView, Permission::MembersProofCreate]))
            ->assertStatus(201);

        $stored = $this->stored(Proof::class)->where('person_id', $person->id)->sole();
        $this->assertSame(null, $stored->recorded_by_person_id);
        $this->assertNotNull($stored->recorded_by_integration_key_id);
    }

    public function test_a_repeat_with_the_same_idempotency_key_answers_the_first_and_records_once(): void
    {
        $person = $this->person();
        $type = $this->proofType();
        $headers = [...$this->signedIn($this->staff(self::RECORDER)), 'Idempotency-Key' => 'sample-proof-'.$this->ids->next()->value];
        $body = ['proofTypeId' => $type->public_id, 'runsOutOn' => $this->dayIn(30)];

        $first = $this->callOperation('POST', $this->proofsOf($person), $body, $headers)->assertStatus(201);
        $second = $this->callOperation('POST', $this->proofsOf($person), $body, $headers);

        $this->assertSame([201, $first->getContent()], [$second->getStatusCode(), $second->getContent()]);
        $this->assertSame(1, $this->stored(Proof::class)->where('person_id', $person->id)->count());
    }

    public function test_a_retired_type_and_a_day_before_today_are_refused(): void
    {
        $person = $this->person();
        $admin = $this->signedIn($this->staff(self::RECORDER));
        $retired = $this->proofType();
        $this->callOperationFromRead('DELETE', '/api/v1/proofTypes/'.$retired->public_id, null, $this->signedIn($this->staff(self::NAMER)))->assertStatus(200);

        $this->callOperation('POST', $this->proofsOf($person), ['proofTypeId' => $retired->public_id, 'runsOutOn' => $this->dayIn(30)], $admin)
            ->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->callOperation('POST', $this->proofsOf($person), ['proofTypeId' => $this->proofType()->public_id, 'runsOutOn' => $this->dayIn(-1)], $admin)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['runsOutOn']]]);

        $this->assertSame(0, $this->stored(Proof::class)->where('person_id', $person->id)->count());
    }

    public function test_an_admin_ends_a_proof_with_a_reason_once(): void
    {
        $person = $this->person();
        $admin = $this->staff(self::RECORDER);
        $proof = $this->proofOf($person, $this->proofType(), $admin);
        $path = $this->proofsOf($person).'/'.$proof->public_id.'/end';

        $this->callOperationFromRead('POST', $path, ['reason' => 'No longer enrolled'], $this->signedIn($admin))
            ->assertStatus(200)->assertJsonPath('holds', false)->assertJsonPath('endReason', 'No longer enrolled')->assertJsonPath('endedBy.id', $admin->public_id);
        $this->callOperationFromRead('POST', $path, ['reason' => 'Again'], $this->signedIn($admin))->assertStatus(409)->assertJsonPath('error.code', 'alreadyEnded');

        $stored = $this->stored(Proof::class)->whereKey($proof->id)->sole();
        $this->assertSame(['No longer enrolled', $admin->id], [$stored->end_reason, $stored->ended_by_person_id]);
        $this->assertSame(1, DB::table('audit_entries')->where('record_type', 'proof')->where('record_public_id', $proof->public_id)->where('operation_id', 'endProof')->count());
    }

    public function test_a_caller_without_the_permission_records_and_ends_none(): void
    {
        $person = $this->person();
        $proof = $this->proofOf($person, $type = $this->proofType(), $this->admin());
        $reader = $this->signedIn($this->staff([Permission::MembersPersonView, Permission::MembersProofView]));

        $this->callOperation('POST', $this->proofsOf($person), ['proofTypeId' => $type->public_id, 'runsOutOn' => $this->dayIn(30)], $reader)
            ->assertStatus(403)->assertJsonPath('error.permission', 'members.proof.create');
        $this->callOperationFromRead('POST', $this->proofsOf($person).'/'.$proof->public_id.'/end', ['reason' => 'Gone'], $reader)
            ->assertStatus(403)->assertJsonPath('error.permission', 'members.proof.end');

        $this->assertSame(1, $this->stored(Proof::class)->where('person_id', $person->id)->whereNull('ended_at')->count());
    }

    public function test_a_person_lists_their_own_without_who_recorded_or_ended_each_or_why(): void
    {
        $person = $this->person();
        $admin = $this->staff(self::RECORDER);
        $type = $this->proofType();
        $older = $this->proofOf($person, $type, $admin);
        $newer = $this->proofOf($person, $type, $admin, 5);

        $own = $this->callOperation('GET', $this->proofsOf($person), headers: $this->signedIn($person))->assertStatus(200);

        $this->assertSame([$newer->public_id, $older->public_id], array_column((array) $own->json('items'), 'id'));
        $this->assertSame(['id', 'etag', 'personId', 'proofType', 'runsOutOn', 'holds', 'recordedAt', 'endedAt'], array_keys((array) $own->json('items.0')));
        $this->assertSame('no-store', $own->headers->get('Cache-Control'));
        $this->callOperation('GET', $this->proofsOf($person), headers: $this->signedIn($this->staff([Permission::MembersPersonView, Permission::MembersProofView])))
            ->assertStatus(200)->assertJsonPath('items.0.recordedBy.id', $admin->public_id)->assertJsonPath('items.0.endReason', null);
    }

    public function test_another_persons_proofs_are_answered_as_nobodys(): void
    {
        $person = $this->person();
        $this->proofOf($person, $this->proofType(), $this->admin());
        $stranger = $this->signedIn($this->person());

        $missing = $this->callOperation('GET', $this->proofsOf($this->unknownId()), headers: $stranger)->assertStatus(403);
        $hidden = $this->callOperation('GET', $this->proofsOf($person), headers: $stranger)->assertStatus(403);

        $this->assertSame($missing->json(), $hidden->json());
    }

    public function test_the_include_is_given_with_the_permission_left_out_without_it_and_continued_by_the_list(): void
    {
        $person = $this->person();
        $type = $this->proofType();
        $admin = $this->admin();
        $proof = $this->proofOf($person, $type, $admin);

        $own = $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'?include=proofs', headers: $this->signedIn($person))->assertStatus(200);
        $other = $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'?include=proofs', headers: $this->signedIn($this->staff([Permission::MembersPersonView])))->assertStatus(200);

        $own->assertJsonPath('included.proofs.items.0.id', $proof->public_id)->assertJsonPath('included.proofs.totalSize', 1);
        $this->assertSame(false, array_key_exists('recordedBy', (array) $own->json('included.proofs.items.0')));
        $this->assertNotContains('proofs', (array) $other->json('includable'));
        $this->assertSame(null, $other->json('included.proofs'));
    }
}
