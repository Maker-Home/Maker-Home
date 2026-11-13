<?php

declare(strict_types=1);

namespace App\Contracts\People;

use App\Models\People\Person;
use App\Support\Audit\RecordGone;
use App\Support\Refusal;

/**
 * Guardians on record (docs/design.md AGE-8): an adult tied to each young person they answer for. A
 * guardian is an adult and a young person is under 18, both by a recorded date of birth, so neither is
 * assumed. What a guardian may reach is PRM-15's, through {@see PersonRelationships}. A change about a
 * person merged into another writes nothing and throws {@see RecordGone}, which the
 * operation answers as not found.
 */
interface Guardianships
{
    /**
     * Tie a guardian to a young person. Tying them again changes nothing.
     *
     * @param  Person  $guardian  The adult.
     * @param  Person  $person  The young person.
     * @return true|Refusal A refusal: `sameRecord` when the two are one, `guardianNotAdult` when the
     *                      guardian is not 18 or more by a recorded date of birth, `notUnder18` when the
     *                      young person is not under 18 by one.
     */
    public function add(Person $guardian, Person $person): true|Refusal;

    /**
     * Untie a guardian from a young person.
     *
     * @param  Person  $guardian  The guardian.
     * @param  Person  $person  The young person.
     * @return bool Whether they were tied.
     */
    public function remove(Person $guardian, Person $person): bool;

    /**
     * The guardians on record for a person, by name.
     *
     * @param  Person  $person  The person.
     * @return list<Person>
     */
    public function guardiansOf(Person $person): array;

    /**
     * The people under 18 a person is a guardian of, by name.
     *
     * @param  Person  $guardian  The guardian.
     * @return list<Person>
     */
    public function youngPeopleOf(Person $guardian): array;
}
