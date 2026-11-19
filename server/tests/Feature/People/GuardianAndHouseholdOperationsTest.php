<?php

declare(strict_types=1);

namespace Tests\Feature\People;

use App\Contracts\People\Guardianships;
use App\Contracts\People\PersonRecords;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\TokenScope;
use App\Models\People\Person;

/**
 * addGuardian, removeGuardian and readHousehold (docs/design.md AGE-8, MEM-2, PRM-15, D142, D187): a
 * guardian is an adult tied to a child under 18, by a members worker; a household is read by every person
 * on its account, a person under 18 or of unknown age among them, and by a holder of the permission for
 * every account, and is not found by anyone else.
 */
final class GuardianAndHouseholdOperationsTest extends PeopleOperationsTestCase
{
    public function test_a_guardian_is_put_on_a_child_s_record_and_taken_off(): void
    {
        $as = $this->signedIn($this->staff(Level::Edit));
        $guardian = $this->person(40);
        $minor = $this->person(9);
        $path = '/api/v1/people/'.$minor->public_id.'/guardians/'.$guardian->public_id;
        $guardianships = $this->app->make(Guardianships::class);

        $this->callOperation('PUT', $path, headers: $as)->assertStatus(204);
        $this->callOperation('PUT', $path, headers: $as)->assertStatus(204);
        $this->assertSame([$guardian->id], array_map(static fn (Person $one): int => $one->id, $guardianships->guardiansOf($minor)));

        $this->callOperation('DELETE', $path, headers: $as)->assertStatus(204);
        $this->callOperation('DELETE', $path, headers: $as)->assertStatus(204);
        $this->assertSame([], $guardianships->guardiansOf($minor));
    }

    public function test_a_guardian_is_refused_for_one_record_a_young_guardian_and_an_adult_child(): void
    {
        $as = $this->signedIn($this->staff(Level::Edit));
        $adult = $this->person(40);
        $teen = $this->person(16);
        $minor = $this->person(9);

        $this->callOperation('PUT', '/api/v1/people/'.$minor->public_id.'/guardians/'.$minor->public_id, headers: $as)->assertStatus(422)->assertJsonPath('error.code', 'sameRecord');
        $this->callOperation('PUT', '/api/v1/people/'.$minor->public_id.'/guardians/'.$teen->public_id, headers: $as)->assertStatus(422)->assertJsonPath('error.code', 'guardianNotAdult');
        $this->callOperation('PUT', '/api/v1/people/'.$adult->public_id.'/guardians/'.$this->person(50)->public_id, headers: $as)->assertStatus(422)->assertJsonPath('error.code', 'notUnder18');
        $this->callOperation('PUT', '/api/v1/people/'.$minor->public_id.'/guardians/'.$this->unknownId(), headers: $as)->assertStatus(404);
        $this->callOperation('PUT', '/api/v1/people/'.$minor->public_id.'/guardians/'.$adult->public_id.'?since=now', headers: $as)->assertStatus(400);

        $this->assertSame([], $this->app->make(Guardianships::class)->guardiansOf($minor));
    }

    public function test_a_guardian_s_relationship_gives_no_hand_in_guardians_and_another_id_answers_as_a_missing_one(): void
    {
        ['guardian' => $guardian, 'minor' => $minor] = $this->asSomeone(fn (): array => $this->fixture->guardianAndMinor());
        $as = $this->signedIn($guardian);
        $other = $this->person(41);

        foreach (['PUT', 'DELETE'] as $method) {
            $child = $this->callOperation($method, '/api/v1/people/'.$minor->public_id.'/guardians/'.$other->public_id, headers: $as)->assertStatus(403);
            $missing = $this->callOperation($method, '/api/v1/people/'.$this->unknownId().'/guardians/'.$other->public_id, headers: $as)->assertStatus(403);
            $this->assertSame($missing->json(), $child->json());
        }
    }

    public function test_every_person_on_a_household_s_account_reads_it(): void
    {
        ['household' => $household, 'payer' => $payer, 'adult' => $adult, 'minor' => $minor] = $this->asSomeone(fn (): array => $this->fixture->household());
        $path = '/api/v1/households/'.$household->public_id;

        foreach ([$payer, $adult, $minor] as $caller) {
            $response = $this->callOperation('GET', $path, headers: $this->signedIn($caller))->assertStatus(200);
            $response->assertJsonPath('id', $household->public_id)->assertJsonPath('payer', ['id' => $payer->public_id, 'name' => $payer->display_name]);
            $this->assertEqualsCanonicalizing([$payer->public_id, $adult->public_id, $minor->public_id], $response->json('people.*.id'));
        }
        // A personal token reaches its own records alone (API-18): the payer's reads the account with
        // no other person on it, and another adult's cannot name the payer, so finds no account.
        $personal = $this->callOperation('GET', $path, headers: $this->signedIn($payer, TokenScope::PersonalToken))->assertStatus(200);
        $this->assertSame([$payer->public_id], $personal->json('people.*.id'));
        $this->callOperation('GET', $path, headers: $this->signedIn($adult, TokenScope::PersonalToken))->assertStatus(404);
        $this->callOperation('GET', $path, headers: $this->signedIn($minor, TokenScope::PersonalToken))->assertStatus(404);
        $this->callOperation('GET', $path, headers: $this->signedIn($this->staff(Level::View)))->assertStatus(200)->assertJsonCount(3, 'people');
    }

    public function test_a_household_is_not_found_by_anyone_off_its_account_exactly_as_one_that_does_not_exist(): void
    {
        ['household' => $household] = $this->asSomeone(fn (): array => $this->fixture->household());
        ['guardian' => $guardian] = $this->asSomeone(fn (): array => $this->fixture->guardianAndMinor());
        $stranger = $this->person();

        $missing = $this->callOperation('GET', '/api/v1/households/'.$this->unknownId(), headers: $this->signedIn($stranger))->assertStatus(404);
        foreach (['a stranger' => $stranger, 'a guardian of someone else' => $guardian] as $case => $caller) {
            $other = $this->callOperation('GET', '/api/v1/households/'.$household->public_id, headers: $this->signedIn($caller))->assertStatus(404);
            $this->assertSame($missing->json(), $other->json(), "For {$case}, the household answers as one that does not exist.");
        }
        $this->callOperation('GET', '/api/v1/households/'.$household->public_id.'?full=1', headers: $this->signedIn($this->staff(Level::View)))->assertStatus(400);
    }

    public function test_a_person_under_18_or_of_unknown_age_on_the_account_reads_who_is_on_it_and_who_pays_and_nothing_else(): void
    {
        ['household' => $household, 'payer' => $payer, 'adult' => $adult, 'minor' => $minor] = $this->asSomeone(fn (): array => $this->fixture->household());
        $this->asSomeone(fn (): Person => $this->app->make(PersonRecords::class)->correctDateOfBirth($adult, null));

        foreach (['a person under 18' => $minor, 'a person of unknown age' => $adult] as $case => $caller) {
            $as = $this->signedIn($caller);
            $read = $this->callOperation('GET', '/api/v1/households/'.$household->public_id, headers: $as)->assertStatus(200);
            $this->assertSame(['id' => $payer->public_id, 'name' => $payer->display_name], $read->json('payer'), $case);
            $this->assertEqualsCanonicalizing([$payer->public_id, $adult->public_id, $minor->public_id], $read->json('people.*.id'), $case);
            $other = $caller->id === $minor->id ? $adult : $minor;
            foreach ([$payer, $other] as $subject) {
                $this->callOperation('GET', '/api/v1/people/'.$subject->public_id, headers: $as)->assertStatus(404);
                $this->callOperation('GET', '/api/v1/people/'.$subject->public_id.'/memberships', headers: $as)->assertStatus(404);
            }
        }
        // A person of unknown age is no household adult to a child on the account.
        $this->callOperation('GET', '/api/v1/people/'.$minor->public_id, headers: $this->signedIn($adult))->assertStatus(404);
    }
}
