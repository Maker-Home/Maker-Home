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
     * @param  ?string  $recordId  The public id of the record the set names (a plan, a role, a certification, a session); null for a set that names none.
     * @param  \DateTimeImmutable  $at  The moment.
     */
    public function contains(Person $person, ?string $recordId, \DateTimeImmutable $at): bool;

    /**
     * Whether the set can be chosen now with a record id, as a page's audience is: for a set that names
     * no record, with none; for one that names a record, with the id of one that can be chosen now. The
     * set decides it, so whoever asks names no record of its own.
     *
     * @param  ?string  $recordId  The public id of the record sent; null where none was.
     */
    public function isChoosable(?string $recordId): bool;

    /**
     * Everyone in the set now, in the order they were first recorded. A person merged into another is
     * never listed: the person kept is.
     *
     * @param  ?string  $recordId  The public id of the record the set names (a plan, a role, a certification, a session); null for a set that names none.
     * @return list<Person>
     */
    public function listPeople(?string $recordId): array;

    /**
     * The names of the records some ids name, as a person reads them: a plan's, a role's or a
     * certification's name, a session's title. Read in a fixed number of statements however many are
     * asked. A set that names no record answers none.
     *
     * @param  list<string>  $recordIds  The records' public ids.
     * @return array<string, string> The name, by the public id; an id not on record is left out.
     */
    public function getRecordNames(array $recordIds): array;
}
