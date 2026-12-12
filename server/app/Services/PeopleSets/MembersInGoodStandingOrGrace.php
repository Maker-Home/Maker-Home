<?php

declare(strict_types=1);

namespace App\Services\PeopleSets;

use App\Contracts\PeopleSets\PeopleSetOfStatus;
use App\Enums\Memberships\Standing;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Models\People\Person;
use App\Support\Memberships\PersonStatus;

/**
 * The members whose standing is good or in grace (docs/design.md MEM-6): everyone who is a member that
 * day ({@see Standing::isMember()}). A person lapsed or suspended is not in it.
 */
final readonly class MembersInGoodStandingOrGrace implements PeopleSetOfStatus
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
     * Where a person stands at a moment.
     *
     * @param  Person  $person  The person.
     * @param  \DateTimeImmutable  $at  The moment.
     */
    #[\Override]
    public function getStatusAt(Person $person, \DateTimeImmutable $at): PersonStatus
    {
        return $this->standing->at($person, $at);
    }

    /**
     * The one choice, null, where the person stands so that they are a member, in good standing or grace.
     *
     * @param  PersonStatus  $standing  Where the person stands.
     * @param  list<?string>  $recordIds  The ids asked: the set names no record.
     * @return list<?string>
     */
    #[\Override]
    public function listRecordsForStatus(PersonStatus $standing, array $recordIds): array
    {
        return ($standing->standing?->isMember() ?? false) ? [null] : [];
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
     * Everyone who is a member now.
     *
     * @param  ?string  $recordId  Always null: the set names no record.
     * @return list<Person>
     */
    #[\Override]
    public function listPeople(?string $recordId): array
    {
        return $this->standing->everyoneNow(self::isIn(...));
    }

    /**
     * Everyone who is a member now whose row key is after one key and up to another, in the order of their
     * row keys: one page of the set.
     *
     * @param  int  $afterKey  The row key to start after.
     * @param  int  $throughKey  The last row key to take.
     * @return list<Person>
     */
    public function peopleBetween(int $afterKey, int $throughKey): array
    {
        return $this->standing->betweenNow($afterKey, $throughKey, self::isIn(...));
    }

    /**
     * Whether a standing is in the set.
     *
     * @param  ?Standing  $standing  The standing; null for a person no membership covers.
     */
    private static function isIn(?Standing $standing): bool
    {
        return $standing?->isMember() ?? false;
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
