<?php

declare(strict_types=1);

namespace Tests\Support\Access;

use App\Contracts\Memberships\MembershipStatuses;
use App\Enums\Memberships\MembershipStatus;
use App\Models\Memberships\Membership;
use App\Models\Memberships\Plan;
use App\Models\People\Household;
use App\Models\People\Person;
use App\Support\Memberships\MembershipDetails;
use App\Support\Memberships\PersonStatus;

/**
 * Standings for a unit test of the decider: where a person stands is what the test said, and each
 * moment asked about is kept. Only a person at a moment is answered; any other question fails the test,
 * since the decider asks nothing else.
 */
final class ScriptedStatuses implements MembershipStatuses
{
    /** The standing every person is answered with; null for none. */
    public ?MembershipStatus $standing = null;

    /** @var list<\DateTimeImmutable> Each moment asked about, in order. */
    public array $askedAt = [];

    /**
     * Where the person stands: what the test said.
     *
     * @param  Person  $person  The person.
     * @param  \DateTimeImmutable  $at  The moment, kept.
     */
    #[\Override]
    public function getStatusAt(Person $person, \DateTimeImmutable $at): PersonStatus
    {
        $this->askedAt[] = $at;

        return new PersonStatus($this->standing, null);
    }

    /**
     * Not asked by the decider.
     *
     * @param  Membership  $membership  The membership.
     * @param  \DateTimeImmutable  $at  The moment.
     *
     * @throws \LogicException Always.
     */
    #[\Override]
    public function getMembershipStatusAt(Membership $membership, \DateTimeImmutable $at): MembershipStatus
    {
        throw new \LogicException('The decider asks only where a person stands at a moment.');
    }

    /**
     * Not asked by the decider.
     *
     * @param  list<Membership>  $memberships  The memberships.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return array<int, MembershipStatus>
     *
     * @throws \LogicException Always.
     */
    #[\Override]
    public function getOwnStatusesAt(array $memberships, \DateTimeImmutable $at): array
    {
        throw new \LogicException('The decider asks only where a person stands at a moment.');
    }

    /**
     * Not asked by the decider.
     *
     * @param  Person  $person  The person.
     * @param  \DateTimeImmutable  $at  The moment.
     *
     * @throws \LogicException Always.
     */
    #[\Override]
    public function isCoveredAt(Person $person, \DateTimeImmutable $at): bool
    {
        throw new \LogicException('The decider asks only where a person stands at a moment.');
    }

    /**
     * Not asked by the decider.
     *
     * @param  list<Membership>  $memberships  The memberships.
     * @return array<int, MembershipDetails>
     *
     * @throws \LogicException Always.
     */
    #[\Override]
    public function getDetailsByMembership(array $memberships): array
    {
        throw new \LogicException('The decider asks only where a person stands at a moment.');
    }

    /**
     * Not asked by the decider.
     *
     * @param  Person  $person  The person.
     * @param  string  $date  The day.
     *
     * @throws \LogicException Always.
     */
    #[\Override]
    public function getStatusOnDate(Person $person, string $date): PersonStatus
    {
        throw new \LogicException('The decider asks only where a person stands at a moment.');
    }

    /**
     * Not asked by the decider.
     *
     * @param  Person  $person  The person.
     *
     * @throws \LogicException Always.
     */
    #[\Override]
    public function getStatusNow(Person $person): PersonStatus
    {
        throw new \LogicException('The decider asks only where a person stands at a moment.');
    }

    /**
     * Not asked by the decider.
     *
     * @param  list<Person>  $people  The people.
     * @return array<int, ?MembershipStatus>
     *
     * @throws \LogicException Always.
     */
    #[\Override]
    public function getStatusesNow(array $people): array
    {
        throw new \LogicException('The decider asks only where a person stands at a moment.');
    }

    /**
     * Not asked by the decider.
     *
     * @param  list<Person>  $people  The people.
     * @return array<int, PersonStatus>
     *
     * @throws \LogicException Always.
     */
    #[\Override]
    public function getPersonStatusesNow(array $people): array
    {
        throw new \LogicException('The decider asks only where a person stands at a moment.');
    }

    /**
     * Not asked by the decider.
     *
     * @param  list<Person>  $people  The people.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return array<int, ?MembershipStatus>
     *
     * @throws \LogicException Always.
     */
    #[\Override]
    public function getStatusesAt(array $people, \DateTimeImmutable $at): array
    {
        throw new \LogicException('The decider asks only where a person stands at a moment.');
    }

    /**
     * Not asked by the decider.
     *
     * @param  list<array{people: list<Person>, at: \DateTimeImmutable}>  $asked  The people at each moment.
     * @return list<array<int, ?MembershipStatus>>
     *
     * @throws \LogicException Always.
     */
    #[\Override]
    public function getStatusesAtMoments(array $asked): array
    {
        throw new \LogicException('The decider asks only where a person stands at a moment.');
    }

    /**
     * Not asked by the decider.
     *
     * @param  list<Person>  $people  The people.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return array<int, PersonStatus>
     *
     * @throws \LogicException Always.
     */
    #[\Override]
    public function getPersonStatusesAt(array $people, \DateTimeImmutable $at): array
    {
        throw new \LogicException('The decider asks only where a person stands at a moment.');
    }

    /**
     * Not asked by the decider.
     *
     * @param  Household  $household  The household.
     *
     * @throws \LogicException Always.
     */
    #[\Override]
    public function getHouseholdPlanNow(Household $household): ?Plan
    {
        throw new \LogicException('The decider asks only where a person stands at a moment.');
    }
}
