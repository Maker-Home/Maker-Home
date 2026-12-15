<?php

declare(strict_types=1);

namespace App\Contracts\PeopleSets;

use App\Models\People\Person;

/**
 * A set of people chosen with a record (a role, a certification, a plan, a session), read for many of its records
 * at once (docs/design.md CNT-7, AGR-4): which of the sets some records name hold one person, as a document's
 * audience is read, in a fixed number of statements however many records are asked. So whatever asks it for
 * every agreement in use pays once for each set, not once for each record.
 */
interface PeopleSetOfRecords extends PeopleSet
{
    /**
     * Which of some records' sets hold a person at a moment, each answered as {@see PeopleSet::contains()} answers
     * it, and, for a set with a longer reading, as {@see PeopleSetWhileRenewable::containsWhileRenewable()} does.
     *
     * @param  Person  $person  The person.
     * @param  list<string>  $recordIds  The records' public ids.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return list<string> The public ids of those whose set holds the person; an id not on record is left out.
     */
    public function listRecordsContaining(Person $person, array $recordIds, \DateTimeImmutable $at): array;
}
