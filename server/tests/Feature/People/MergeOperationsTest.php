<?php

declare(strict_types=1);

namespace Tests\Feature\People;

use App\Contracts\People\Households;
use App\Contracts\People\SignInAddresses;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Models\People\Household;
use App\Models\People\Person;
use App\Support\Refusal;

/**
 * mergePeople and mergePeopleWithSignIn (docs/design.md MEM-14, PRM-2, SEC-59): a merge of two records
 * where neither has a sign-in is a members manager's; one where either has a sign-in belongs to the
 * other operation, a system admin's, with a fresh proof each time, and keeps exactly the sign-in chosen.
 * Both keep both histories, and two people in different households are not merged.
 */
final class MergeOperationsTest extends PeopleOperationsTestCase
{
    public function test_merge_people_merges_two_records_with_no_sign_in(): void
    {
        $as = $this->signedIn($this->staff(Level::Manage));
        $kept = $this->person();
        $merged = $this->person();

        $response = $this->callOperation('POST', '/api/v1/people/'.$kept->public_id.'/merges', ['mergedPersonId' => $merged->public_id], $as)->assertStatus(200);

        $response->assertJsonPath('id', $kept->public_id);
        $this->assertSame($kept->id, $this->fresh($merged)->merged_into_person_id);
        $this->assertCount(1, array_filter($this->announced(HookName::PersonMerged), static fn (array $about): bool => $about['mergedPersonId'] === $merged->public_id));
        $this->callOperation('GET', '/api/v1/people/'.$merged->public_id, headers: $as)->assertStatus(404);
    }

    public function test_a_merge_is_refused_when_both_hold_a_sign_in_unless_the_operation_with_sign_in_is_used(): void
    {
        $manager = $this->signedIn($this->staff(Level::Manage, [Permission::MembersPersonMergeWithSignIn]));
        $kept = $this->asSomeone(fn (): Person => $this->fixture->withSignIn());
        $merged = $this->asSomeone(fn (): Person => $this->fixture->withSignIn());
        $mergedAddress = $this->app->make(SignInAddresses::class)->of($merged)?->value;

        $this->callOperation('POST', '/api/v1/people/'.$kept->public_id.'/merges', ['mergedPersonId' => $merged->public_id], $manager)
            ->assertStatus(422)->assertJsonPath('error.code', 'signInOnRecord');
        $this->assertNull($this->fresh($merged)->merged_into_person_id);

        $this->callOperation('POST', '/api/v1/people/'.$kept->public_id.'/signInMerges', ['mergedPersonId' => $merged->public_id, 'keepSignInOfPersonId' => $merged->public_id], $manager)
            ->assertStatus(200)->assertJsonPath('signInAddress', $mergedAddress);
        $this->assertSame($kept->id, $this->fresh($merged)->merged_into_person_id);
        $asked = end($this->proofs->asked);
        $this->assertIsArray($asked);
        $this->assertSame('mergePeopleWithSignIn', $asked[1], 'A fresh proof was asked for this merge.');
    }

    public function test_a_merge_with_a_sign_in_needs_its_permission_and_a_fresh_proof(): void
    {
        $manager = $this->signedIn($this->staff(Level::Manage));
        $admin = $this->signedIn($this->staff(Level::Manage, [Permission::MembersPersonMergeWithSignIn]));
        $kept = $this->asSomeone(fn (): Person => $this->fixture->withSignIn());
        $merged = $this->person();
        $body = ['mergedPersonId' => $merged->public_id, 'keepSignInOfPersonId' => $kept->public_id];

        $this->callOperation('POST', '/api/v1/people/'.$kept->public_id.'/signInMerges', $body, $manager)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->proofs->given = false;
        $this->callOperation('POST', '/api/v1/people/'.$kept->public_id.'/signInMerges', $body, $admin)->assertStatus(403)->assertJsonPath('error.code', 'freshProofNeeded');

        $this->assertNull($this->fresh($merged)->merged_into_person_id);
    }

    public function test_a_merge_refuses_one_record_an_unknown_one_a_sign_in_of_neither_and_two_households(): void
    {
        $as = $this->signedIn($this->staff(Level::Manage, [Permission::MembersPersonMergeWithSignIn]));
        $person = $this->person();
        $other = $this->person();
        ['payer' => $payer] = $this->asSomeone(fn (): array => $this->fixture->household());
        $elsewhere = $this->person();
        $this->asSomeone(fn (): Household|Refusal => $this->app->make(Households::class)->create($elsewhere));
        $path = '/api/v1/people/'.$person->public_id;

        $this->callOperation('POST', $path.'/merges', ['mergedPersonId' => $person->public_id], $as)->assertStatus(422)->assertJsonPath('error.code', 'sameRecord');
        $this->callOperation('POST', $path.'/merges', ['mergedPersonId' => $this->unknownId()], $as)->assertStatus(422)
            ->assertJsonPath('error.code', 'unknownReference')->assertJsonStructure(['error' => ['fields' => ['mergedPersonId']]]);
        $this->callOperation('POST', $path.'/signInMerges', ['mergedPersonId' => $other->public_id, 'keepSignInOfPersonId' => $payer->public_id], $as)
            ->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->callOperation('POST', '/api/v1/people/'.$payer->public_id.'/merges', ['mergedPersonId' => $elsewhere->public_id], $as)
            ->assertStatus(409)->assertJsonPath('error.code', 'householdConflict');
        $this->callOperation('POST', $path.'/merges', ['mergedPersonId' => $other->public_id, 'why' => 'same'], $as)->assertStatus(400);

        $this->assertNull($this->fresh($other)->merged_into_person_id);
        $this->assertNull($this->fresh($elsewhere)->merged_into_person_id);
    }

    public function test_a_member_merging_answers_the_same_for_another_person_s_record_and_one_that_does_not_exist(): void
    {
        ['payer' => $payer, 'adult' => $adult] = $this->asSomeone(fn (): array => $this->fixture->household());
        $as = $this->signedIn($payer);

        foreach (['/merges' => ['mergedPersonId' => $payer->public_id], '/signInMerges' => ['mergedPersonId' => $payer->public_id, 'keepSignInOfPersonId' => $payer->public_id]] as $tail => $body) {
            $other = $this->callOperation('POST', '/api/v1/people/'.$adult->public_id.$tail, $body, $as)->assertStatus(403);
            $missing = $this->callOperation('POST', '/api/v1/people/'.$this->unknownId().$tail, $body, $as)->assertStatus(403);
            $this->assertSame($missing->json(), $other->json());
        }
        $this->assertNull($this->fresh($payer)->merged_into_person_id);
    }
}
