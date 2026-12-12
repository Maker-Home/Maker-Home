<?php

declare(strict_types=1);

namespace App\Contracts\People;

use App\Enums\Catalogue\Relationship;
use App\Models\People\Person;
use App\Support\PublicId;

/**
 * Which relationships of PRM-15 hold between a caller's person and a record's person (docs/design.md
 * PRM-15, SEC-10, D124), answered from the records at the moment asked. The permission function asks
 * it; it decides no permission itself.
 *
 * `own` holds for the person themselves; `guardian` for a guardian on record of a person under 18 by a
 * recorded date of birth, so it ends on the eighteenth birthday by itself (AGE-7), and `child` the other
 * way, for that person to their guardian, ending on the same day; `payer` for the payer of the
 * household the record's person is in; `householdAdult` for another person of 18 or more in that
 * household who is not its payer; `householdUnder18` for any other person in it who is not its payer,
 * under 18 or with no date of birth on record (D187, R75). A person merged into another holds none.
 * `taskListRole` is a task list's, not a person's, and is never answered here.
 */
interface PersonRelationships
{
    /**
     * The relationships that hold, in the catalogue's order. The caller's person is the record the asker
     * already holds, so a list asks no read of the caller for each record (SEC-48).
     *
     * @param  Person  $caller  The caller's person.
     * @param  Person  $subject  The person the record belongs to.
     * @return list<Relationship>
     */
    public function getRelationships(Person $caller, Person $subject): array;

    /**
     * The relationships that hold to each of many people, as {@see getRelationships()} answers for one, in a few
     * reads however many people there are.
     *
     * @param  PublicId  $callerPersonId  The caller's person.
     * @param  list<Person>  $subjects  The people the records belong to.
     * @return array<int, list<Relationship>> By each person's row key, in the catalogue's order.
     */
    public function getRelationshipsByPerson(PublicId $callerPersonId, array $subjects): array;

    /**
     * The people a relationship may hold to from the caller's person: the person themself, the people on
     * a household with them now, its payer among them, the people they are the guardian of on record and
     * their own guardians. It is more than {@see self::getRelationships()} answers, which says which hold; it is
     * read once, so a list that may name only the people related to the caller asks of those alone and
     * never of everyone on record (SEC-48).
     *
     * @param  PublicId  $callerPersonId  The caller's person.
     * @return list<Person> None for a person not on file or merged into another.
     */
    public function getRelatedPeople(PublicId $callerPersonId): array;
}
