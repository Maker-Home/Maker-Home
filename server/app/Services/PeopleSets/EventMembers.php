<?php

declare(strict_types=1);

namespace App\Services\PeopleSets;

use App\Contracts\PeopleSets\PeopleSetOfStatus;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Models\People\Person;
use App\Support\Memberships\PersonStatus;

/**
 * The members as events and classes count them (docs/design.md EVT-1, EVT-3, MEM-24): everyone in good standing
 * or in grace, and anyone pending only because their paid first term waits for a course
 * ({@see PersonStatus::isEventMember()}). They register at the member price and for events for members. Events
 * alone follow it: every other member set is unchanged, and no record names this one ({@see PeopleSetKey::eventsAlone()}).
 */
final readonly class EventMembers implements PeopleSetOfStatus
{
    /**
     * @param  StandingPeopleReader  $standing  Where people stand.
     */
    public function __construct(private StandingPeopleReader $standing) {}

    /**
     * The set of members as events count them.
     */
    #[\Override]
    public function key(): PeopleSetKey
    {
        return PeopleSetKey::EventMembers;
    }

    /**
     * Whether the person is a member as events count one at the moment.
     *
     * @param  Person  $person  The person.
     * @param  ?string  $recordId  Always null: the set names no record.
     * @param  \DateTimeImmutable  $at  The moment.
     */
    #[\Override]
    public function contains(Person $person, ?string $recordId, \DateTimeImmutable $at): bool
    {
        return $this->standing->at($person, $at)->isEventMember();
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
     * The one choice, null, where the person is a member as events count one.
     *
     * @param  PersonStatus  $standing  Where the person stands.
     * @param  list<?string>  $recordIds  The ids asked: the set names no record.
     * @return list<?string>
     */
    #[\Override]
    public function listRecordsForStatus(PersonStatus $standing, array $recordIds): array
    {
        return $standing->isEventMember() ? [null] : [];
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
     * Everyone who is a member as events count one now.
     *
     * @param  ?string  $recordId  Always null: the set names no record.
     * @return list<Person>
     */
    #[\Override]
    public function listPeople(?string $recordId): array
    {
        return $this->standing->everyoneStandingNow(static fn (PersonStatus $standing): bool => $standing->isEventMember());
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
