<?php

declare(strict_types=1);

namespace App\Services\PeopleSets;

use App\Contracts\PeopleSets\PeopleSet;
use App\Enums\Memberships\Standing;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Models\People\Person;

/**
 * The members whose standing is good or in grace (docs/design.md MEM-6): everyone who is a member that
 * day ({@see Standing::isMember()}). A person paused, lapsed or suspended is not in it.
 */
final readonly class MembersInGoodStandingOrGrace implements PeopleSet
{
    /**
     * @param  StandingPeopleReader  $standing  Where people stand.
     */
    public function __construct(private StandingPeopleReader $standing) {}

    /**
     * The set of members in good standing or grace.
     */
    #[\Override]
    public function key(): PeopleSetKey
    {
        return PeopleSetKey::GoodStandingOrGrace;
    }

    /**
     * Whether the person is a member at the moment.
     *
     * @param  Person  $person  The person.
     * @param  ?string  $recordId  Always null: the set names no record.
     * @param  \DateTimeImmutable  $at  The moment.
     */
    #[\Override]
    public function contains(Person $person, ?string $recordId, \DateTimeImmutable $at): bool
    {
        return $this->standing->at($person, $at)->standing?->isMember() ?? false;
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
     * Everyone who is a member now.
     *
     * @param  ?string  $recordId  Always null: the set names no record.
     * @return list<Person>
     */
    #[\Override]
    public function people(?string $recordId): array
    {
        return $this->standing->everyoneNow(static fn (?Standing $standing): bool => $standing?->isMember() ?? false);
    }
}
