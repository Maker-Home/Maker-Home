<?php

declare(strict_types=1);

namespace App\Services\PeopleSets;

use App\Contracts\PeopleSets\PeopleSetOfStatus;
use App\Enums\Memberships\MembershipStatus;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Models\People\Person;
use App\Support\Memberships\PersonStatus;

/**
 * The members whose standing is good (docs/design.md MEM-6): a person in grace, lapsed or suspended
 * is not in it.
 */
final readonly class MembersInGoodStanding implements PeopleSetOfStatus
{
    /**
     * @param  PeopleStatusReader  $status  Where people stand.
     */
    public function __construct(private PeopleStatusReader $status) {}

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
        return $this->status->at($person, $at)->status === MembershipStatus::Good;
    }

    /**
     * Where a person stands at a moment.
     *
     * @param  Person  $person  The person.
     * @param  \DateTimeImmutable  $at  The moment.
     */
    #[\Override]
    public function getStatusAt(Person $person, \DateTimeImmutable $at): PersonStatus
    {
        return $this->status->at($person, $at);
    }

    /**
     * The one choice, null, where the person stands so that their standing is good.
     *
     * @param  PersonStatus  $status  Where the person stands.
     * @param  list<?string>  $recordIds  The ids asked: the set names no record.
     * @return list<?string>
     */
    #[\Override]
    public function listRecordsForStatus(PersonStatus $status, array $recordIds): array
    {
        return $status->status === MembershipStatus::Good ? [null] : [];
    }

    /**
     * The set names no record, so it is chosen with none.
     *
     * @param  ?string  $recordId  The record id sent; none is taken.
     */
    #[\Override]
    public function isChoosable(?string $recordId): bool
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
    public function listPeople(?string $recordId): array
    {
        return $this->status->everyoneNow(static fn (?MembershipStatus $status): bool => $status === MembershipStatus::Good);
    }

    /**
     * The set names no record, so it names none.
     *
     * @param  list<string>  $recordIds  The ids asked about.
     * @return array<string, string>
     */
    #[\Override]
    public function getRecordNames(array $recordIds): array
    {
        return [];
    }
}
