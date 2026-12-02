<?php

declare(strict_types=1);

namespace App\Contracts\PeopleSets;

use App\Models\People\Person;
use App\Support\Memberships\PersonStanding;

/**
 * A set of people decided by where a person stands as a member (docs/design.md MSG-3, CNT-7, AGR-4): whoever asks
 * several such sets of one person at one moment reads the person's standing once, from any of them, and hands it
 * to each. Nothing keeps the standing past the one call.
 */
interface PeopleSetOfStanding extends PeopleSet
{
    /**
     * Where a person stands at a moment, read as the set reads it.
     *
     * @param  Person  $person  The person.
     * @param  \DateTimeImmutable  $at  The moment.
     */
    public function standingAt(Person $person, \DateTimeImmutable $at): PersonStanding;

    /**
     * Which of some choices of the set hold a person who stands so, each answered as
     * {@see PeopleSet::contains()} answers it: a set that names no record is asked with the one id null.
     *
     * @param  PersonStanding  $standing  Where the person stands at the moment asked.
     * @param  list<?string>  $recordIds  The records' public ids; null for a set that names none.
     * @return list<?string> Those whose set holds the person.
     */
    public function heldByStanding(PersonStanding $standing, array $recordIds): array;
}
