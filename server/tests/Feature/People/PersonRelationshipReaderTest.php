<?php

declare(strict_types=1);

namespace Tests\Feature\People;

use App\Contracts\People\GuardianshipRepository;
use App\Contracts\People\PersonMerger;
use App\Contracts\People\PersonRelationships;
use App\Contracts\People\PersonRepository;
use App\Enums\Catalogue\Relationship;
use App\Models\People\Person;

/**
 * The relationships of PRM-15, each answered from the records at the moment asked (docs/design.md
 * PRM-15, SEC-10, AGE-7, D142).
 */
final class PersonRelationshipReaderTest extends PeopleTestCase
{
    private PersonRelationships $relationships;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->relationships = $this->app->make(PersonRelationships::class);
    }

    public function test_a_person_is_their_own_and_nothing_else(): void
    {
        ['payer' => $payer] = $this->fixture->household();

        $this->assertSame([Relationship::Own], $this->between($payer, $payer));
    }

    public function test_the_payer_of_a_household_is_payer_of_its_people(): void
    {
        ['payer' => $payer, 'adult' => $adult] = $this->fixture->household();

        $this->assertSame([Relationship::Payer], $this->between($payer, $adult));
    }

    public function test_another_adult_of_the_household_is_a_household_adult_and_not_a_payer(): void
    {
        ['payer' => $payer, 'adult' => $adult, 'minor' => $minor] = $this->fixture->household();

        $this->assertSame([Relationship::HouseholdAdult], $this->between($adult, $payer));
        $this->assertSame([Relationship::HouseholdAdult], $this->between($adult, $minor));
    }

    public function test_a_young_person_of_the_household_is_on_its_account_and_not_a_household_adult(): void
    {
        ['payer' => $payer, 'adult' => $adult, 'minor' => $minor] = $this->fixture->household();

        $this->assertSame([Relationship::HouseholdUnder18, Relationship::Child], $this->between($minor, $payer));
        $this->assertSame([Relationship::HouseholdUnder18], $this->between($minor, $adult));
    }

    public function test_a_person_of_the_household_with_no_date_of_birth_is_on_it_as_an_adult(): void
    {
        ['payer' => $payer, 'adult' => $adult] = $this->fixture->household();
        $this->app->make(PersonRepository::class)->correctDateOfBirth($adult, null);

        $this->assertSame([Relationship::HouseholdAdult], $this->between($adult, $payer));
        $this->assertSame([Relationship::Payer], $this->between($payer, $adult));
    }

    public function test_a_guardian_of_a_young_person_is_their_guardian(): void
    {
        ['guardian' => $guardian, 'minor' => $minor] = $this->fixture->guardianAndMinor();

        $this->assertSame([Relationship::Guardian], $this->between($guardian, $minor));
        $this->assertSame([Relationship::Child], $this->between($minor, $guardian));
    }

    public function test_a_payer_who_is_a_guardian_holds_both(): void
    {
        ['payer' => $payer, 'minor' => $minor] = $this->fixture->household();

        $this->assertSame([Relationship::Payer, Relationship::Guardian], $this->between($payer, $minor));
    }

    public function test_a_guardian_s_reach_ends_on_the_eighteenth_birthday(): void
    {
        $start = $this->fifteenth();
        $this->travelTo($start);
        ['guardian' => $guardian, 'minor' => $minor] = $this->fixture->guardianAndMinor(17);
        $eighteenth = $start->startOfDay()->addYear();

        $this->travelTo($eighteenth->subSecond());
        $this->assertSame([Relationship::Guardian], $this->between($guardian, $minor));
        $this->assertSame([Relationship::Child], $this->between($minor, $guardian));
        $this->travelTo($eighteenth);
        $this->assertSame([], $this->between($guardian, $minor));
        $this->assertSame([], $this->between($minor, $guardian));
    }

    public function test_a_stranger_holds_nothing_and_a_guardian_of_another_holds_nothing(): void
    {
        ['minor' => $minor] = $this->fixture->guardianAndMinor();
        ['guardian' => $otherGuardian] = $this->fixture->guardianAndMinor();

        $this->assertSame([], $this->between($this->fixture->person(), $minor));
        $this->assertSame([], $this->between($otherGuardian, $minor));
    }

    public function test_a_merged_person_holds_nothing_and_nothing_is_held_over_one(): void
    {
        ['guardian' => $guardian, 'minor' => $minor] = $this->fixture->guardianAndMinor();
        $kept = $this->fixture->person(42);
        $this->app->make(PersonMerger::class)->merge($kept, $guardian);
        $merged = $this->fresh($guardian);

        $this->assertSame([], $this->between($merged, $minor));
        $this->assertSame([], $this->between($merged, $merged));
        $this->assertSame([Relationship::Guardian], $this->between($kept, $minor));
        $this->assertTrue($this->app->make(GuardianshipRepository::class)->add($kept, $minor));
    }

    /**
     * The relationships the first person holds to the second.
     *
     * @param  Person  $caller  The caller's person.
     * @param  Person  $subject  The record's person.
     * @return list<Relationship>
     */
    private function between(Person $caller, Person $subject): array
    {
        return $this->relationships->getRelationships($caller, $subject);
    }
}
