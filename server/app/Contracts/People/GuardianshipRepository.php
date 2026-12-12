<?php

declare(strict_types=1);

namespace App\Contracts\People;

use App\Models\People\Person;
use App\Support\Audit\RecordGone;
use App\Support\Refusal;

/**
 * Guardians on record (docs/design.md AGE-8): an adult tied to each child they answer for. A guardian
 * is an adult by a recorded date of birth, never assumed. A child is under 18 as {@see Minors} decides it:
 * by the date of birth, else the age saved on them, else the band a plan added them as. Neither side of a
 * tie is answered once {@see Minors} no longer says the child is under 18 (AGE-7). What a guardian may reach is PRM-15's, through {@see PersonRelationships}. A change about a
 * person merged into another writes nothing and throws {@see RecordGone}, which the
 * operation answers as not found.
 */
interface GuardianshipRepository
{
    /**
     * Tie a guardian to a child. Tying them again changes nothing.
     *
     * @param  Person  $guardian  The adult.
     * @param  Person  $person  The child.
     * @return true|Refusal A refusal: `sameRecord` when the two are one, `guardianNotAdult` when the
     *                      guardian is not 18 or more by a recorded date of birth, `notUnder18` when the
     *                      child is not under 18 as {@see Minors} decides it.
     */
    public function add(Person $guardian, Person $person): true|Refusal;

    /**
     * Tie the payer of a plan to a child they add to it (MEM-2, AGE-8, D271): the child's date of birth is not
     * asked of the payer, and is recorded by an admin at orientation, so the child is tied while no age is on
     * record, as one under 18 by one on record is. Tying them again changes nothing.
     *
     * @param  Person  $guardian  The payer.
     * @param  Person  $child  The child.
     * @return true|Refusal A refusal: `sameRecord` when the two are one, `guardianNotAdult` when the payer is not
     *                      18 or more by a recorded date of birth, `notUnder18` when an age on record makes
     *                      the child 18 or more.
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
     * The guardians on record for a person while they are under 18 as {@see Minors} decides it, by
     * name; none once they are not.
     *
     * @param  Person  $person  The person.
     * @return list<Person>
     */
    public function getGuardians(Person $person): array;

    /**
     * The guardians on record of each of some people, as {@see getGuardians()} answers it for one, read in
     * a fixed number of statements for them all.
     *
     * @param  list<Person>  $people  The people.
     * @return array<int, list<Person>> By the person's row key, their guardians by name; a person with none, or not under 18, is left out.
     */
    public function getGuardiansByPerson(array $people): array;

    /**
     * The children a person is a guardian of who are under 18 as {@see Minors} decides it, by name.
     *
     * @param  Person  $guardian  The guardian.
     * @return list<Person>
     */
    public function getChildren(Person $guardian): array;

    /**
     * The children under 18 each of some people is a guardian of, as {@see getChildren()} answers for one,
     * in a fixed number of reads.
     *
     * @param  list<Person>  $guardians  The people.
     * @return array<int, list<Person>> By the people's row keys; a person who is no child's guardian is not there.
     */
    public function getChildrenByGuardian(array $guardians): array;

    /**
     * Whether any guardian is tied to a person on record, whatever their age reads now: a record that holds
     * them to be a child, which their own date of birth may not contradict (PRM-10).
     *
     * @param  Person  $person  The person.
     */
    public function hasGuardianOnRecord(Person $person): bool;
}
