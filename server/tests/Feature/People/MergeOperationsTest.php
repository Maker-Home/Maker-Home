<?php

declare(strict_types=1);

namespace Tests\Feature\People;

use App\Contracts\People\HouseholdRepository;
use App\Contracts\People\SignInAddressRepository;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Models\People\Household;
use App\Models\People\Person;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;

/**
 * mergePeople and mergePeopleWithSignIn (docs/design.md MEM-14, PRM-2, SEC-59): a merge of two records
 * where neither has a sign-in is a members manager's; one where either has a sign-in belongs to the
 * other operation, a system admin's, with a reauthentication each time, and keeps exactly the sign-in chosen.
 * Both keep both histories, and two people in different households, or with different dates of birth,
 * are not merged. Nobody merges their own record with one that holds a permission they lack, and a merge
 * that moves a role is a system admin's.
 */
final class MergeOperationsTest extends PeopleOperationsTestCase
{
    public function test_merge_people_merges_two_records_with_no_sign_in(): void
    {
        $as = $this->signedIn($this->staff(self::everyPermissionOf([Area::Members])));
        $kept = $this->person();
        $merged = $this->person();

        $response = $this->callOperation('POST', '/api/v1/people/'.$kept->public_id.'/merge', ['mergedPersonId' => $merged->public_id], $this->withTagOf('/api/v1/people/'.$kept->public_id, $as))->assertStatus(200);

        $response->assertJsonPath('id', $kept->public_id);
        $this->assertSame($kept->id, $this->fresh($merged)->merged_into_person_id);
        $this->assertCount(1, array_filter($this->announced(HookName::PersonMerged), static fn (array $about): bool => $about['mergedPersonId'] === $merged->public_id));
        $this->callOperation('GET', '/api/v1/people/'.$merged->public_id, headers: $as)->assertStatus(404);
    }

    public function test_a_merge_is_refused_when_both_hold_a_sign_in_unless_the_operation_with_sign_in_is_used(): void
    {
        $manager = $this->signedIn($this->staff(self::everyPermissionOf([Area::Members])));
        $kept = $this->asSomeone(fn (): Person => $this->fixture->withSignIn());
        $merged = $this->asSomeone(fn (): Person => $this->fixture->withSignIn());
        $mergedAddress = $this->app->make(SignInAddressRepository::class)->findForPerson($merged)?->value;

        $this->callOperation('POST', '/api/v1/people/'.$kept->public_id.'/merge', ['mergedPersonId' => $merged->public_id], $this->withTagOf('/api/v1/people/'.$kept->public_id, $manager))
            ->assertStatus(422)->assertJsonPath('error.code', 'signInOnRecord');
        $this->assertNull($this->fresh($merged)->merged_into_person_id);

        $this->callOperation('POST', '/api/v1/people/'.$kept->public_id.'/mergeWithSignIn', ['mergedPersonId' => $merged->public_id, 'keepSignInOfPersonId' => $merged->public_id], $this->withTagOf('/api/v1/people/'.$kept->public_id, $manager))
            ->assertStatus(200)->assertJsonPath('signInAddress', $mergedAddress);
        $this->assertSame($kept->id, $this->fresh($merged)->merged_into_person_id);
        $asked = end($this->reauthentications->asked);
        $this->assertIsArray($asked);
        $this->assertSame('mergePeopleWithSignIn', $asked[1], 'A reauthentication was asked for this merge.');
    }

    public function test_a_merge_with_a_sign_in_needs_its_permission_and_a_reauthentication(): void
    {
        $manager = $this->signedIn($this->staff(self::everyPermissionOf([Area::Members], [Permission::MembersPersonMergeWithSignIn])));
        $admin = $this->signedIn($this->staff(self::everyPermissionOf([Area::Members])));
        $kept = $this->asSomeone(fn (): Person => $this->fixture->withSignIn());
        $merged = $this->person();
        $body = ['mergedPersonId' => $merged->public_id, 'keepSignInOfPersonId' => $kept->public_id];

        $this->callOperation('POST', '/api/v1/people/'.$kept->public_id.'/mergeWithSignIn', $body, $this->withTagOf('/api/v1/people/'.$kept->public_id, $manager))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->reauthentications->given = false;
        $this->callOperation('POST', '/api/v1/people/'.$kept->public_id.'/mergeWithSignIn', $body, $this->withTagOf('/api/v1/people/'.$kept->public_id, $admin))->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');

        $this->assertNull($this->fresh($merged)->merged_into_person_id);
    }

    public function test_a_merge_refuses_one_record_an_unknown_one_a_sign_in_of_neither_and_two_households(): void
    {
        $as = $this->signedIn($this->staff(self::everyPermissionOf([Area::Members])));
        $person = $this->person();
        $other = $this->person();
        ['payer' => $payer] = $this->asSomeone(fn (): array => $this->fixture->household());
        $elsewhere = $this->person();
        $this->asSomeone(fn (): Household|Refusal => $this->app->make(HouseholdRepository::class)->create($elsewhere));
        $path = '/api/v1/people/'.$person->public_id;

        $this->callOperation('POST', $path.'/merge', ['mergedPersonId' => $person->public_id], $this->withTagOf($path, $as))->assertStatus(422)->assertJsonPath('error.code', 'sameRecord');
        $this->callOperation('POST', $path.'/merge', ['mergedPersonId' => $this->unknownId()], $this->withTagOf($path, $as))->assertStatus(422)
            ->assertJsonPath('error.code', 'unknownReference')->assertJsonStructure(['error' => ['fields' => ['mergedPersonId']]]);
        $this->callOperation('POST', $path.'/mergeWithSignIn', ['mergedPersonId' => $other->public_id, 'keepSignInOfPersonId' => $payer->public_id], $this->withTagOf($path, $as))
            ->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->callOperation('POST', '/api/v1/people/'.$payer->public_id.'/merge', ['mergedPersonId' => $elsewhere->public_id], $this->withTagOf('/api/v1/people/'.$payer->public_id, $as))
            ->assertStatus(409)->assertJsonPath('error.code', 'householdConflict');
        $this->callOperation('POST', $path.'/merge', ['mergedPersonId' => $other->public_id, 'why' => 'same'], $this->withTagOf($path, $as))->assertStatus(400);

        $this->assertNull($this->fresh($other)->merged_into_person_id);
        $this->assertNull($this->fresh($elsewhere)->merged_into_person_id);
    }

    public function test_nobody_merges_their_own_record_with_one_that_holds_a_permission_they_lack(): void
    {
        $manager = $this->staff(self::everyPermissionOf([Area::Members]));
        $as = $this->signedIn($manager);
        $other = $this->person();
        $this->grantRoleTo($other, $this->role([Permission::EventsCheckInTabletView]));
        $ownTag = $this->withTagOf('/api/v1/people/'.$manager->public_id, $as);
        $otherTag = $this->withTagOf('/api/v1/people/'.$other->public_id, $as);
        $entries = $this->auditCount();

        $this->callOperation('POST', '/api/v1/people/'.$manager->public_id.'/merge', ['mergedPersonId' => $other->public_id], $ownTag)
            ->assertStatus(422)->assertJsonPath('error.code', 'ownRecord');
        $this->callOperation('POST', '/api/v1/people/'.$other->public_id.'/mergeWithSignIn', ['mergedPersonId' => $manager->public_id, 'keepSignInOfPersonId' => $other->public_id], $otherTag)
            ->assertStatus(422)->assertJsonPath('error.code', 'ownRecord');

        $this->assertNull($this->fresh($other)->merged_into_person_id);
        $this->assertNull($this->fresh($manager)->merged_into_person_id);
        $this->assertSame($entries, $this->auditCount());
    }

    public function test_a_merge_that_moves_a_role_belongs_to_a_system_admin_through_either_operation(): void
    {
        $manager = $this->signedIn($this->staff(self::everyPermissionOf([Area::Members])));
        $holder = $this->asSomeone(fn (): Person => $this->fixture->withSignIn());
        $this->grantRoleTo($holder, $this->role(self::everyPermissionOf([Area::Events])));
        $plain = $this->person();
        $signsIn = $this->asSomeone(fn (): Person => $this->fixture->withSignIn());

        $this->callOperation('POST', '/api/v1/people/'.$plain->public_id.'/mergeWithSignIn', ['mergedPersonId' => $holder->public_id, 'keepSignInOfPersonId' => $holder->public_id], $this->withTagOf('/api/v1/people/'.$plain->public_id, $manager))
            ->assertStatus(403)->assertJsonPath('error.code', 'roleHolder');
        $roleOnly = $this->person();
        $this->grantRoleTo($roleOnly, $this->role(self::everyPermissionOf([Area::Events])));
        $this->callOperation('POST', '/api/v1/people/'.$plain->public_id.'/merge', ['mergedPersonId' => $roleOnly->public_id], $this->withTagOf('/api/v1/people/'.$plain->public_id, $manager))
            ->assertStatus(403)->assertJsonPath('error.code', 'roleHolder');
        $this->assertNull($this->fresh($holder)->merged_into_person_id);
        $this->assertNull($this->fresh($roleOnly)->merged_into_person_id);

        $admin = $this->admin();
        $this->grantRoleTo($admin, $this->role(self::everyPermissionOf([Area::Members])));
        $this->callOperation('POST', '/api/v1/people/'.$signsIn->public_id.'/mergeWithSignIn', ['mergedPersonId' => $holder->public_id, 'keepSignInOfPersonId' => $holder->public_id], $this->withTagOf('/api/v1/people/'.$signsIn->public_id, $this->signedIn($admin)))
            ->assertStatus(200);
        $this->assertSame($signsIn->id, $this->fresh($holder)->merged_into_person_id);
    }

    public function test_a_merge_of_two_records_with_different_dates_of_birth_is_refused(): void
    {
        $as = $this->signedIn($this->staff(self::everyPermissionOf([Area::Members])));
        $kept = $this->person(30);
        $merged = $this->person(31);

        $this->callOperation('POST', '/api/v1/people/'.$kept->public_id.'/merge', ['mergedPersonId' => $merged->public_id], $this->withTagOf('/api/v1/people/'.$kept->public_id, $as))
            ->assertStatus(409)->assertJsonPath('error.code', 'dateOfBirthConflict');

        $this->assertNull($this->fresh($merged)->merged_into_person_id);
    }

    public function test_a_member_merging_answers_the_same_for_another_person_s_record_and_one_that_does_not_exist(): void
    {
        ['payer' => $payer, 'adult' => $adult] = $this->asSomeone(fn (): array => $this->fixture->household());
        $as = $this->signedIn($payer);

        foreach (['/merge' => ['mergedPersonId' => $payer->public_id], '/mergeWithSignIn' => ['mergedPersonId' => $payer->public_id, 'keepSignInOfPersonId' => $payer->public_id]] as $tail => $body) {
            $other = $this->callOperation('POST', '/api/v1/people/'.$adult->public_id.$tail, $body, $as)->assertStatus(403);
            $missing = $this->callOperation('POST', '/api/v1/people/'.$this->unknownId().$tail, $body, $as)->assertStatus(403);
            $this->assertSame($missing->json(), $other->json());
        }
        $this->assertNull($this->fresh($payer)->merged_into_person_id);
    }

    /**
     * How many entries the audit trail holds.
     */
    private function auditCount(): int
    {
        return DB::table('audit_entries')->count();
    }
}
