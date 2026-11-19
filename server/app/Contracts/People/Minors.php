<?php

declare(strict_types=1);

namespace App\Contracts\People;

use App\Models\People\Person;
use App\Support\People\AgeOnRecord;

/**
 * Whether a person is under 18 for an agreement's rule (docs/design.md AGR-8, MEM-22, AGE-7): the one place
 * it is decided, which every reader of it asks. It is read in this order: from the date of birth, on the
 * day asked, in the organization's days; else from the age the person stated; else from the age band a
 * plan added them as; else they are not under 18, and sign as an adult. Nothing is stored about it.
 */
interface Minors
{
    /**
     * What is on record of the age of each of some people, read in one statement for them all.
     *
     * @param  list<Person>  $people  The people.
     * @return array<int, AgeOnRecord> By the people's row keys.
     */
    public function agesOnRecord(array $people): array;

    /**
     * What is on record of one person's age.
     *
     * @param  Person  $person  The person.
     */
    public function ageOnRecord(Person $person): AgeOnRecord;

    /**
     * Whether a person is under 18 at a moment, by what is on record of their age.
     *
     * @param  AgeOnRecord  $age  What is on record.
     * @param  \DateTimeImmutable  $at  The moment; for a date of birth only its day in the organization's zone counts.
     */
    public function isUnder18On(AgeOnRecord $age, \DateTimeImmutable $at): bool;

    /**
     * Whether a person is under 18 now.
     *
     * @param  Person  $person  The person.
     */
    public function isUnder18(Person $person): bool;
}
