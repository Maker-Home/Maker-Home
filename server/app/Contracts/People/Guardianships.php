<?php

declare(strict_types=1);

namespace App\Contracts\People;

use App\Models\People\Person;
use App\Support\Audit\RecordGone;
use App\Support\Refusal;

/**
 * Guardians on record (docs/design.md AGE-8): an adult tied to each child they answer for. A guardian
 * is an adult and a child is under 18, both by a recorded date of birth, so neither is assumed, and
 * neither side of a tie is answered once the child is 18 (AGE-7). What a guardian may reach is PRM-15's, through {@see PersonRelationships}. A change about a
 * person merged into another writes nothing and throws {@see RecordGone}, which the
 * operation answers as not found.
 */
interface Guardianships
{
    /**
     * Tie a guardian to a child. Tying them again changes nothing.
     *
     * @param  Person  $guardian  The adult.
     * @param  Person  $person  The child.
     * @return true|Refusal A refusal: `sameRecord` when the two are one, `guardianNotAdult` when the
     *                      guardian is not 18 or more by a recorded date of birth, `notUnder18` when the
     *                      child is not under 18 by one.
     */
    public function add(Person $guardian, Person $person): true|Refusal;

    /**
     * Tie the payer of a plan to a child they add to it (MEM-2, AGE-8, D271): the child's date of birth is not
     * asked of the payer, and is recorded by an admin at orientation, so the child is tied while none is on
     * record, as one under 18 by a recorded one is. Tying them again changes nothing.
     *
     * @param  Person  $guardian  The payer.
     * @param  Person  $child  The child.
     * @return true|Refusal A refusal: `sameRecord` when the two are one, `guardianNotAdult` when the payer is not
     *                      18 or more by a recorded date of birth, `notUnder18` when a date of birth on record
     *                      makes the child 18 or more.
     */
    public function addPlanChild(Person $guardian, Person $child): true|Refusal;

    /**
     * Untie a guardian from a child.
     *
     * @param  Person  $guardian  The guardian.
     * @param  Person  $person  The child.
     * @return bool Whether they were tied.
     */
    public function remove(Person $guardian, Person $person): bool;

    /**
     * The guardians on record for a person while they are under 18 by a recorded date of birth, by
     * name; none from the eighteenth birthday on.
     *
     * @param  Person  $person  The person.
     * @return list<Person>
     */
    public function guardiansOf(Person $person): array;

    /**
     * The children under 18 a person is a guardian of, by name.
     *
     * @param  Person  $guardian  The guardian.
     * @return list<Person>
     */
    public function childrenOf(Person $guardian): array;
}
