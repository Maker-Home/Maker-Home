<?php

declare(strict_types=1);

namespace Tests\Feature\People;

use App\Contracts\People\Guardianships;
use App\Contracts\People\PersonRecords;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Permission;
use App\Models\People\Person;
use Tests\ApiTestCase;

/**
 * addGuardian, removeGuardian and readHousehold (docs/design.md AGE-8, MEM-2, PRM-15, D142, D187): a
 * guardian is an adult tied to a child under 18, by a members worker; a household is read by every person
 * on its account, a person under 18 or of unknown age among them, and by a holder of the permission for
 * every account, and is refused to anyone else as one that does not exist is.
 */
final class GuardianAndHouseholdOperationsTest extends PeopleOperationsTestCase
{
    public function test_a_guardian_is_put_on_a_child_s_record_and_taken_off(): void
    {
        $as = $this->signedIn($this->staff(self::everyPermissionOf([Area::Members])));
        $guardian = $this->person(40);
        $minor = $this->person(9);
        $path = '/api/v1/people/'.$minor->public_id.'/guardians/'.$guardian->public_id;
        $add = '/api/v1/people/'.$minor->public_id.'/guardians';
        $guardianships = $this->app->make(Guardianships::class);

        $this->callOperation('POST', $add, ['guardianPersonId' => $guardian->public_id], $as)->assertStatus(204);
        $this->callOperation('POST', $add, ['guardianPersonId' => $guardian->public_id], $as)->assertStatus(204);
        $this->assertSame([$guardian->id], array_map(static fn (Person $one): int => $one->id, $guardianships->guardiansOf($minor)));

        $this->callOperation('DELETE', $path, headers: $as)->assertStatus(204);
        $this->callOperation('DELETE', $path, headers: $as)->assertStatus(204);
        $this->assertSame([], $guardianships->guardiansOf($minor));
    }

    public function test_a_guardian_is_refused_for_one_record_a_young_guardian_and_an_adult_child(): void
    {
        $as = $this->signedIn($this->staff(self::everyPermissionOf([Area::Members])));
        $adult = $this->person(40);
        $teen = $this->person(16);
        $minor = $this->person(9);

        $this->callOperation('POST', '/api/v1/people/'.$minor->public_id.'/guardians', ['guardianPersonId' => $minor->public_id], $as)->assertStatus(422)->assertJsonPath('error.code', 'sameRecord');
        $this->callOperation('POST', '/api/v1/people/'.$minor->public_id.'/guardians', ['guardianPersonId' => $teen->public_id], $as)->assertStatus(422)->assertJsonPath('error.code', 'guardianNotAdult');
        $this->callOperation('POST', '/api/v1/people/'.$adult->public_id.'/guardians', ['guardianPersonId' => $this->person(50)->public_id], $as)->assertStatus(422)->assertJsonPath('error.code', 'notUnder18');
        $this->callOperation('POST', '/api/v1/people/'.$minor->public_id.'/guardians', ['guardianPersonId' => (string) $this->unknownId()], $as)->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->callOperation('POST', '/api/v1/people/'.$minor->public_id.'/guardians?since=now', ['guardianPersonId' => $adult->public_id], $as)->assertStatus(400);

        $this->assertSame([], $this->app->make(Guardianships::class)->guardiansOf($minor));
    }

    public function test_a_guardian_s_relationship_gives_no_hand_in_guardians_and_another_id_answers_as_a_missing_one(): void
    {
        ['guardian' => $guardian, 'minor' => $minor] = $this->asSomeone(fn (): array => $this->fixture->guardianAndMinor());
        $as = $this->signedIn($guardian);
        $other = $this->person(41);

        $child = $this->callOperation('POST', '/api/v1/people/'.$minor->public_id.'/guardians', ['guardianPersonId' => $other->public_id], $as)->assertStatus(403);
        $missing = $this->callOperation('POST', '/api/v1/people/'.$this->unknownId().'/guardians', ['guardianPersonId' => $other->public_id], $as)->assertStatus(403);
        $this->assertSame($missing->json(), $child->json());
        $child = $this->callOperation('DELETE', '/api/v1/people/'.$minor->public_id.'/guardians/'.$other->public_id, headers: $as)->assertStatus(403);
        $missing = $this->callOperation('DELETE', '/api/v1/people/'.$this->unknownId().'/guardians/'.$other->public_id, headers: $as)->assertStatus(403);
        $this->assertSame($missing->json(), $child->json());
    }

    public function test_every_person_on_a_household_s_account_reads_it(): void
    {
        ['household' => $household, 'payer' => $payer, 'adult' => $adult, 'minor' => $minor] = $this->asSomeone(fn (): array => $this->fixture->household());
        $path = '/api/v1/households/'.$household->public_id;

        // Each of them, signed in or by a personal token, which reaches what its person reaches (API-18).
        foreach ([$payer, $adult, $minor] as $caller) {
            foreach ([$this->signedIn($caller), $this->signedInWithPersonalToken($caller)] as $headers) {
                $response = $this->callOperation('GET', $path, headers: $headers)->assertStatus(200);
                $response->assertJsonPath('id', $household->public_id)->assertJsonPath('payer', ['id' => $payer->public_id, 'name' => $payer->display_name]);
                $this->assertEqualsCanonicalizing([$payer->public_id, $adult->public_id, $minor->public_id], $response->json('people.*.id'));
            }
        }
        $this->callOperation('GET', $path, headers: $this->signedIn($this->staff([Permission::MembersPersonView, Permission::MembersMembershipView])))->assertStatus(200)->assertJsonCount(3, 'people');
    }

    public function test_a_household_is_refused_to_anyone_off_its_account_exactly_as_one_that_does_not_exist(): void
    {
        ['household' => $household] = $this->asSomeone(fn (): array => $this->fixture->household());
        ['guardian' => $guardian] = $this->asSomeone(fn (): array => $this->fixture->guardianAndMinor());
        $stranger = $this->person();

        $missing = $this->callOperation('GET', '/api/v1/households/'.$this->unknownId(), headers: $this->signedIn($stranger))->assertStatus(403);
        foreach (['a stranger' => $stranger, 'a guardian of someone else' => $guardian] as $case => $caller) {
            $other = $this->callOperation('GET', '/api/v1/households/'.$household->public_id, headers: $this->signedIn($caller))->assertStatus(403);
            $this->assertSame($missing->json(), $other->json(), "For {$case}, the household answers as one that does not exist.");
        }
        $this->callOperation('GET', '/api/v1/households/'.$household->public_id.'?full=1', headers: $this->signedIn($this->staff([Permission::MembersPersonView, Permission::MembersMembershipView])))->assertStatus(400);
    }

    public function test_a_person_under_18_or_of_unknown_age_on_the_account_reads_who_is_on_it_and_who_pays_and_nothing_else(): void
    {
        ['household' => $household, 'payer' => $payer, 'adult' => $adult, 'minor' => $minor] = $this->asSomeone(fn (): array => $this->fixture->household());
        $this->asSomeone(fn (): Person => $this->app->make(PersonRecords::class)->correctDateOfBirth($adult, null));

        foreach (['a person under 18' => $minor, 'a person of unknown age' => $adult] as $case => $caller) {
            $as = $this->signedIn($caller);
            $read = $this->callOperation('GET', '/api/v1/households/'.$household->public_id, headers: $as)->assertStatus(200);
            $this->assertSame(['id' => $payer->public_id, 'name' => $payer->display_name], ApiTestCase::withoutTags($read->json('payer')), $case);
            $this->assertEqualsCanonicalizing([$payer->public_id, $adult->public_id, $minor->public_id], $read->json('people.*.id'), $case);
            $other = $caller->id === $minor->id ? $adult : $minor;
            foreach ([$payer, $other] as $subject) {
                $this->callOperation('GET', '/api/v1/people/'.$subject->public_id, headers: $as)->assertStatus(403);
                $this->callOperation('GET', '/api/v1/people/'.$subject->public_id.'/memberships', headers: $as)->assertStatus(403);
            }
        }
        // A person of unknown age is no household adult to a child on the account.
        $this->callOperation('GET', '/api/v1/people/'.$minor->public_id, headers: $this->signedIn($adult))->assertStatus(403);
    }
}
