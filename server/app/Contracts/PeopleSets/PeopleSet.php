<?php

declare(strict_types=1);

namespace App\Contracts\PeopleSets;

use App\Enums\PeopleSets\PeopleSetKey;
use App\Models\People\Person;

/**
 * One set of people (docs/design.md MSG-3, CNT-1, SLK-4, P6): who is in it is worked out from what is
 * recorded when asked, for a moment past or now, and nothing keeps the answer.
 */
interface PeopleSet
{
    /**
     * Which set it is.
     */
    public function key(): PeopleSetKey;

    /**
     * Whether a person is in the set at a moment.
     *
     * @param  Person  $person  The person.
     * @param  ?string  $recordId  The public id of the plan or role the set names; null for a set that names none.
     * @param  \DateTimeImmutable  $at  The moment.
     */
    public function contains(Person $person, ?string $recordId, \DateTimeImmutable $at): bool;

    /**
     * Whether the set can be chosen now with a record id, as a page's audience is: for a set that names
     * no record, with none; for one that names a plan or a role, with the id of one that can be chosen
     * now. The set decides it, so whoever asks names no plan and no role.
     *
     * @param  ?string  $recordId  The public id of the plan or role sent; null where none was.
     */
    public function choosable(?string $recordId): bool;

    /**
     * Everyone in the set now, in the order they were first recorded. A person merged into another is
     * never listed: the person kept is.
     *
     * @param  ?string  $recordId  The public id of the plan or role the set names; null for a set that names none.
     * @return list<Person>
     */
    public function people(?string $recordId): array;
}
