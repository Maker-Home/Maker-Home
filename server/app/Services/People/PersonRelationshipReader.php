<?php

declare(strict_types=1);

namespace App\Services\People;

use App\Contracts\People\Minors;
use App\Contracts\People\PersonAges;
use App\Contracts\People\PersonRelationships;
use App\Contracts\People\PersonRepository;
use App\Enums\Catalogue\Relationship;
use App\Models\People\Guardianship;
use App\Models\People\Household;
use App\Models\People\HouseholdMember;
use App\Models\People\Person;
use App\Support\Api\RequestMemo;
use App\Support\PublicId;
use Illuminate\Database\Eloquent\Builder;
use Psr\Clock\ClockInterface;

/**
 * The relationships of PRM-15 between two people (docs/design.md PRM-15, SEC-10, AGE-7, D142), read
 * from the guardianships, the households and the dates of birth at the moment asked. It decides no
 * permission: the permission function asks it, and the rows of PRM-15 say what each relationship
 * reaches.
 *
 * It is the one place a person's place on a household's account is judged by their age: another person
 * on the account is a household adult to the others unless {@see Minors} says they are under 18, by the
 * date of birth, else the age saved on them, else the band a plan added them as, so one with none of the
 * three on record is an adult; one under 18 sees what a person under 18 sees (D187, R75, AGE-1). A
 * guardian and their child each hold a relationship to the other while the child is under 18 as {@see Minors} decides it, by the date of birth, else the age saved
 * on them, else the band a plan added them as, and neither after (AGE-7).
 *
 * Within a request that only reads ({@see RequestMemo}), the relationships between two people are read once:
 * those a page read for many people at once answer each later question about one of them, so a page whose
 * every row is checked against its caller costs the same for one row as for thirty.
 */
final readonly class PersonRelationshipReader implements PersonRelationships
{
    /** Where the relationships between two people are kept within a request, by the two people's row keys. */
    private const string BETWEEN = self::class.'::between';

    /**
     * @param  PersonRepository  $people  Finds the caller's person.
     * @param  PersonAges  $ages  Who is 18 or more by a recorded date of birth, who needs no guardian's tie looked for.
     * @param  Minors  $minors  Who is under 18, for a place on a household's account and a guardian's tie.
     * @param  ClockInterface  $clock  The time now.
     * @param  RequestMemo  $memo  Keeps the relationships read within a request that only reads.
     */
    public function __construct(
        private PersonRepository $people,
        private PersonAges $ages,
        private Minors $minors,
        private ClockInterface $clock,
        private RequestMemo $memo,
    ) {}

    /**
     * The relationships that hold.
     *
     * @param  Person  $caller  The caller's person, as the asker read it.
     * @param  Person  $subject  The person the record belongs to.
     * @return list<Relationship>
     */
    #[\Override]
    public function getRelationships(Person $caller, Person $subject): array
    {
        /** @var list<Relationship> */
        return $this->memo->one(self::BETWEEN, $caller->id.'/'.$subject->id, fn (): array => $this->read($caller, $subject));
    }

    /**
     * The relationships that hold between two people, read from the records.
     *
     * @param  Person  $caller  The caller's person, as the asker read it.
     * @param  Person  $subject  The person the record belongs to.
     * @return list<Relationship>
     */
    private function read(Person $caller, Person $subject): array
    {
        if ($subject->isMerged() || $caller->isMerged()) {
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
            $relationships[] = $this->minors->isUnder18($caller) ? Relationship::HouseholdUnder18 : Relationship::HouseholdAdult;
        }
        // A person who is 18 or more by a recorded date of birth is under 18 by nothing else, since the date
        // of birth is read first (Minors): no tie is looked for on their side. Where either may be
        // under 18, the ties between the two are read once, both ways.
        $subjectMayBeUnder18 = ! $this->ages->isKnownAdult($subject);
        $callerMayBeUnder18 = ! $this->ages->isKnownAdult($caller);
        $guardians = $subjectMayBeUnder18 || $callerMayBeUnder18 ? $this->guardiansBetween($caller, $subject) : [];
        if ($subjectMayBeUnder18 && in_array($caller->id, $guardians, true) && $this->minors->isUnder18($subject)) {
            $relationships[] = Relationship::Guardian;
        }
        if ($callerMayBeUnder18 && in_array($subject->id, $guardians, true) && $this->minors->isUnder18($caller)) {
            $relationships[] = Relationship::Child;
        }

        return $relationships;
    }

    /**
     * The relationships that hold to each of many people, read at once: the caller, their household, the
     * guardianships between them and the people, and whether the people tied are under 18, each once.
     *
     * @param  PublicId  $callerPersonId  The caller's person.
     * @param  list<Person>  $subjects  The people the records belong to.
     * @return array<int, list<Relationship>> By each person's row key.
     */
    #[\Override]
    public function getRelationshipsByPerson(PublicId $callerPersonId, array $subjects): array
    {
        $answers = [];
        foreach ($subjects as $subject) {
            $answers[$subject->id] = [];
        }
        $caller = $subjects === [] ? null : $this->people->find($callerPersonId->value);
        if ($caller === null) {
            return $answers;
        }
        $keys = array_values(array_map(static fn (Person $subject): int => $subject->id, array_filter($subjects, static fn (Person $subject): bool => ! $subject->isMerged() && $subject->id !== $caller->id)));
        $places = HouseholdMember::query()->whereIn('person_id', [$caller->id, ...$keys])->whereNull('last_day')->pluck('household_id', 'person_id')->all();
        $callerPlace = $places[$caller->id] ?? null;
        $household = $callerPlace === null ? null : Household::query()->whereKey($callerPlace)->first();
        $guardianOf = $keys === [] ? [] : Guardianship::query()->where('guardian_person_id', $caller->id)->whereIn('person_id', $keys)->pluck('person_id')->all();
        $childOf = $keys === [] ? [] : Guardianship::query()->where('person_id', $caller->id)->whereIn('guardian_person_id', $keys)->pluck('guardian_person_id')->all();
        $tied = array_values(array_filter($subjects, static fn (Person $subject): bool => in_array($subject->id, $guardianOf, true)));
        $ages = $this->minors->getAgesOnRecordByPerson([$caller, ...$tied]);
        $now = $this->clock->now();
        $callerUnder18 = $this->minors->isUnder18OnDate($ages[$caller->id], $now);
        foreach ($subjects as $subject) {
            if ($subject->isMerged()) {
                continue;
            }
            if ($subject->id === $caller->id) {
                $answers[$subject->id] = [Relationship::Own];

                continue;
            }
            $relationships = [];
            if ($household !== null && ($places[$subject->id] ?? null) === $household->id) {
                $relationships[] = $household->payer_person_id === $caller->id ? Relationship::Payer : ($callerUnder18 ? Relationship::HouseholdUnder18 : Relationship::HouseholdAdult);
            }
            if (in_array($subject->id, $guardianOf, true) && $this->minors->isUnder18OnDate($ages[$subject->id], $now)) {
                $relationships[] = Relationship::Guardian;
            }
            if ($callerUnder18 && in_array($subject->id, $childOf, true)) {
                $relationships[] = Relationship::Child;
            }
            $answers[$subject->id] = $relationships;
        }
        foreach ($answers as $key => $relationships) {
            $this->memo->put(self::BETWEEN, $caller->id.'/'.$key, $relationships);
        }

        return $answers;
    }

    /**
     * The people a relationship may hold to from the caller's person.
     *
     * @param  PublicId  $callerPersonId  The caller's person.
     * @return list<Person>
     */
    #[\Override]
    public function getRelatedPeople(PublicId $callerPersonId): array
    {
        $caller = $this->people->find($callerPersonId->value);
        if ($caller === null || $caller->isMerged()) {
            return [];
        }
        $households = HouseholdMember::query()->where('person_id', $caller->id)->whereNull('last_day')->pluck('household_id')->all();
        $keys = [
            $caller->id,
            ...HouseholdMember::query()->whereIn('household_id', $households)->whereNull('last_day')->pluck('person_id')->all(),
            ...Household::query()->whereIn('id', $households)->pluck('payer_person_id')->all(),
            ...Guardianship::query()->where('guardian_person_id', $caller->id)->pluck('person_id')->all(),
            ...Guardianship::query()->where('person_id', $caller->id)->pluck('guardian_person_id')->all(),
        ];

        return array_values(Person::query()->whereIn('id', array_values(array_unique($keys)))->whereNull('merged_into_person_id')->orderBy('id')->get()->all());
    }

    /**
     * Which of two people is on record as a guardian of the other, read in one statement.
     *
     * @param  Person  $one  One of the two.
     * @param  Person  $other  The other.
     * @return list<int> The row keys of those of the two who are a guardian of the other.
     */
    private function guardiansBetween(Person $one, Person $other): array
    {
        return array_values(Guardianship::query()
            ->where(static function (Builder $either) use ($one, $other): void {
                $either->where(static function (Builder $tie) use ($one, $other): void {
                    $tie->where('guardian_person_id', $one->id)->where('person_id', $other->id);
                })->orWhere(static function (Builder $tie) use ($one, $other): void {
                    $tie->where('guardian_person_id', $other->id)->where('person_id', $one->id);
                });
            })
            ->pluck('guardian_person_id')
            ->all());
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
