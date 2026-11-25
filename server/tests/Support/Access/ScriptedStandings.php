<?php

declare(strict_types=1);

namespace Tests\Support\Access;

use App\Contracts\Memberships\MembershipStandings;
use App\Enums\Memberships\Standing;
use App\Models\Memberships\Membership;
use App\Models\Memberships\Plan;
use App\Models\People\Household;
use App\Models\People\Person;
use App\Support\Memberships\MembershipFacts;
use App\Support\Memberships\PersonStanding;

/**
 * Standings for a unit test of the decider: where a person stands is what the test said, and each
 * moment asked about is kept. Only a person at a moment is answered; any other question fails the test,
 * since the decider asks nothing else.
 */
final class ScriptedStandings implements MembershipStandings
{
    /** The standing every person is answered with; null for none. */
    public ?Standing $standing = null;

    /** @var list<\DateTimeImmutable> Each moment asked about, in order. */
    public array $askedAt = [];

    /**
     * Where the person stands: what the test said.
     *
     * @param  Person  $person  The person.
     * @param  \DateTimeImmutable  $at  The moment, kept.
     */
    #[\Override]
    public function personAt(Person $person, \DateTimeImmutable $at): PersonStanding
    {
        $this->askedAt[] = $at;

        return new PersonStanding($this->standing, null);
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
    public function membershipAt(Membership $membership, \DateTimeImmutable $at): Standing
    {
        throw new \LogicException('The decider asks only where a person stands at a moment.');
    }

    /**
     * Not asked by the decider.
     *
     * @param  list<Membership>  $memberships  The memberships.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return array<int, Standing>
     *
     * @throws \LogicException Always.
     */
    #[\Override]
    public function ownStandingsAt(array $memberships, \DateTimeImmutable $at): array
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
    public function coveredInForceAt(Person $person, \DateTimeImmutable $at): bool
    {
        throw new \LogicException('The decider asks only where a person stands at a moment.');
    }

    /**
     * Not asked by the decider.
     *
     * @param  list<Membership>  $memberships  The memberships.
     * @return array<int, MembershipFacts>
     *
     * @throws \LogicException Always.
     */
    #[\Override]
    public function factsOf(array $memberships): array
    {
        throw new \LogicException('The decider asks only where a person stands at a moment.');
    }

    /**
     * Not asked by the decider.
     *
     * @param  Person  $person  The person.
     * @param  string  $day  The day.
     *
     * @throws \LogicException Always.
     */
    #[\Override]
    public function personOn(Person $person, string $day): PersonStanding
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
    public function personNow(Person $person): PersonStanding
    {
        throw new \LogicException('The decider asks only where a person stands at a moment.');
    }

    /**
     * Not asked by the decider.
     *
     * @param  list<Person>  $people  The people.
     * @return array<int, ?Standing>
     *
     * @throws \LogicException Always.
     */
    #[\Override]
    public function peopleNow(array $people): array
    {
        throw new \LogicException('The decider asks only where a person stands at a moment.');
    }

    /**
     * Not asked by the decider.
     *
     * @param  list<Person>  $people  The people.
     * @return array<int, PersonStanding>
     *
     * @throws \LogicException Always.
     */
    #[\Override]
    public function peopleStandingsNow(array $people): array
    {
        throw new \LogicException('The decider asks only where a person stands at a moment.');
    }

    /**
     * Not asked by the decider.
     *
     * @param  list<Person>  $people  The people.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return array<int, ?Standing>
     *
     * @throws \LogicException Always.
     */
    #[\Override]
    public function peopleAt(array $people, \DateTimeImmutable $at): array
    {
        throw new \LogicException('The decider asks only where a person stands at a moment.');
    }

    /**
     * Not asked by the decider.
     *
     * @param  list<array{people: list<Person>, at: \DateTimeImmutable}>  $asked  The people at each moment.
     * @return list<array<int, ?Standing>>
     *
     * @throws \LogicException Always.
     */
    #[\Override]
    public function peopleAtMoments(array $asked): array
    {
        throw new \LogicException('The decider asks only where a person stands at a moment.');
    }

    /**
     * Not asked by the decider.
     *
     * @param  list<Person>  $people  The people.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return array<int, PersonStanding>
     *
     * @throws \LogicException Always.
     */
    #[\Override]
    public function peopleStandingsAt(array $people, \DateTimeImmutable $at): array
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
    public function householdPlanNow(Household $household): ?Plan
    {
        throw new \LogicException('The decider asks only where a person stands at a moment.');
    }
}
