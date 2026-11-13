<?php

declare(strict_types=1);

namespace App\Services\People;

use App\Contracts\People\PersonAges;
use App\Contracts\People\PersonRecords;
use App\Contracts\People\PersonRelationships;
use App\Enums\Catalogue\Relationship;
use App\Models\People\Guardianship;
use App\Models\People\Household;
use App\Models\People\HouseholdMember;
use App\Models\People\Person;
use App\Support\PublicId;

/**
 * The relationships of PRM-15 between two people (docs/design.md PRM-15, SEC-10, AGE-7, D142), read
 * from the guardianships, the households and the dates of birth at the moment asked. It decides no
 * permission: the permission function asks it, and the rows of PRM-15 say what each relationship
 * reaches.
 *
 * It is the one place a person's place on a household's account is judged by their age: another person
 * on the account who is 18 or more by a recorded date of birth is a household adult to the others, and
 * one who is under 18, or whose date of birth is not on record, is not known to be an adult and sees
 * what a person under 18 sees (D187, R75). A guardian and their child each hold a relationship to the
 * other while the child is under 18 by a recorded date of birth, and neither after (AGE-7).
 */
final readonly class PersonRelationshipReader implements PersonRelationships
{
    /**
     * @param  PersonRecords  $people  Finds the caller's person.
     * @param  PersonAges  $ages  Who is under 18 and who is an adult.
     */
    public function __construct(
        private PersonRecords $people,
        private PersonAges $ages,
    ) {}

    /**
     * The relationships that hold.
     *
     * @param  PublicId  $callerPersonId  The caller's person.
     * @param  Person  $subject  The person the record belongs to.
     * @return list<Relationship>
     */
    #[\Override]
    public function between(PublicId $callerPersonId, Person $subject): array
    {
        if ($subject->isMerged()) {
            return [];
        }
        $caller = $this->people->find($callerPersonId->value);
        if ($caller === null) {
            return [];
        }
        if ($caller->id === $subject->id) {
            return [Relationship::Own];
        }
        $relationships = [];
        $household = $this->sharedHousehold($caller, $subject);
        if ($household !== null && $household->payer_person_id === $caller->id) {
            $relationships[] = Relationship::Payer;
        }
        if ($household !== null && $household->payer_person_id !== $caller->id) {
            $relationships[] = $this->ages->isKnownAdult($caller) ? Relationship::HouseholdAdult : Relationship::HouseholdUnder18;
        }
        if ($this->ages->isKnownUnder18($subject)
            && Guardianship::query()->where('guardian_person_id', $caller->id)->where('person_id', $subject->id)->exists()) {
            $relationships[] = Relationship::Guardian;
        }
        if ($this->ages->isKnownUnder18($caller)
            && Guardianship::query()->where('guardian_person_id', $subject->id)->where('person_id', $caller->id)->exists()) {
            $relationships[] = Relationship::Child;
        }

        return $relationships;
    }

    /**
     * The household both people are in, if they share one.
     *
     * @param  Person  $caller  The caller's person.
     * @param  Person  $subject  The record's person.
     */
    private function sharedHousehold(Person $caller, Person $subject): ?Household
    {
        $places = HouseholdMember::query()->whereIn('person_id', [$caller->id, $subject->id])->whereNull('last_day')->pluck('household_id')->all();
        if (count($places) !== 2 || $places[0] !== $places[1]) {
            return null;
        }

        return Household::query()->whereKey($places[0])->first();
    }
}
