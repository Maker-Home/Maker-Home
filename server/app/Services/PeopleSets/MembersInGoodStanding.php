<?php

declare(strict_types=1);

namespace App\Services\PeopleSets;

use App\Contracts\PeopleSets\PeopleSet;
use App\Enums\Memberships\Standing;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Models\People\Person;

/**
 * The members whose standing is good (docs/design.md MEM-6): a person in grace, lapsed or suspended
 * is not in it.
 */
final readonly class MembersInGoodStanding implements PeopleSet
{
    /**
     * @param  StandingPeopleReader  $standing  Where people stand.
     */
    public function __construct(private StandingPeopleReader $standing) {}

    /**
     * The set of members in good standing.
     */
    #[\Override]
    public function key(): PeopleSetKey
    {
        return PeopleSetKey::GoodStanding;
    }

    /**
     * Whether the person's standing is good at the moment.
     *
     * @param  Person  $person  The person.
     * @param  ?string  $recordId  Always null: the set names no record.
     * @param  \DateTimeImmutable  $at  The moment.
     */
    #[\Override]
    public function contains(Person $person, ?string $recordId, \DateTimeImmutable $at): bool
    {
        return $this->standing->at($person, $at)->standing === Standing::Good;
    }

    /**
     * The set names no record, so it is chosen with none.
     *
     * @param  ?string  $recordId  The record id sent; none is taken.
     */
    #[\Override]
    public function choosable(?string $recordId): bool
    {
        return $recordId === null;
    }

    /**
     * Everyone whose standing is good now.
     *
     * @param  ?string  $recordId  Always null: the set names no record.
     * @return list<Person>
     */
    #[\Override]
    public function people(?string $recordId): array
    {
        return $this->standing->everyoneNow(static fn (?Standing $standing): bool => $standing === Standing::Good);
    }

    /**
     * The set names no record, so it names none.
     *
     * @param  list<string>  $recordIds  The ids asked about.
     * @return array<string, string>
     */
    #[\Override]
    public function recordNames(array $recordIds): array
    {
        return [];
    }
}
