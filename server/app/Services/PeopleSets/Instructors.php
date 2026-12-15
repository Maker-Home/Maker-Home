<?php

declare(strict_types=1);

namespace App\Services\PeopleSets;

use App\Contracts\PeopleSets\PeopleSet;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Models\People\Person;
use App\Services\Programs\ProgramInstructorCheck;

/**
 * The instructors (docs/design.md MSG-3, CERT-11): the people on the list of instructors of any program not
 * retired, as the programs part says who is on a program's list, which is whoever holds the program's
 * certification for its teachers, current or due for renewal. A program's instructors are the people
 * certified to teach it, so a person whose holding lapsed, or whose only program is retired, is not in it.
 * It is chosen with no record.
 */
final readonly class Instructors implements PeopleSet
{
    /**
     * @param  ProgramInstructorCheck  $instructors  Who is on a program's list, now or at a moment.
     */
    public function __construct(private ProgramInstructorCheck $instructors) {}

    /**
     * The set of instructors.
     */
    #[\Override]
    public function key(): PeopleSetKey
    {
        return PeopleSetKey::Instructors;
    }

    /**
     * Whether the person was on the list of a program not retired at the moment.
     *
     * @param  Person  $person  The person.
     * @param  ?string  $recordId  Always null: the set names no record.
     * @param  \DateTimeImmutable  $at  The moment.
     */
    #[\Override]
    public function contains(Person $person, ?string $recordId, \DateTimeImmutable $at): bool
    {
        return $this->instructors->onAnyListAt($person, $at);
    }

    /**
     * The set names no record, so it is chosen with none.
     *
     * @param  ?string  $recordId  The record id sent; none is taken.
     */
    #[\Override]
    public function isChoosable(?string $recordId): bool
    {
        return $recordId === null;
    }

    /**
     * Everyone on the list of a program not retired now, in one statement.
     *
     * @param  ?string  $recordId  Always null: the set names no record.
     * @return list<Person>
     */
    #[\Override]
    public function listPeople(?string $recordId): array
    {
        return array_values(Person::query()->whereIn('id', $this->instructors->onAnyListNow())->whereNull('merged_into_person_id')->orderBy('id')->get()->all());
    }

    /**
     * The set names no record, so it names none.
     *
     * @param  list<string>  $recordIds  The ids asked about.
     * @return array<string, string>
     */
    #[\Override]
    public function getRecordNames(array $recordIds): array
    {
        return [];
    }
}
