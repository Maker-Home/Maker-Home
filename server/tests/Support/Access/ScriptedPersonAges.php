<?php

declare(strict_types=1);

namespace Tests\Support\Access;

use App\Contracts\People\PersonAges;
use App\Models\People\Person;
use App\Support\People\AgeBand;

/**
 * Ages for a unit test of the decider: every person is in the band the test said, none unless it says, and
 * each moment asked about is kept. Only a band at a moment is answered; any other question fails the test,
 * since the decider asks nothing else.
 */
final class ScriptedPersonAges implements PersonAges
{
    /** The band every person is in; null for no date of birth. */
    public ?AgeBand $band = null;

    /** @var list<\DateTimeImmutable> Each moment asked about, in order. */
    public array $askedAt = [];

    /**
     * The band: what the test said.
     *
     * @param  Person  $person  The person.
     * @param  \DateTimeImmutable  $at  The moment, kept.
     */
    #[\Override]
    public function getBandAt(Person $person, \DateTimeImmutable $at): ?AgeBand
    {
        $this->askedAt[] = $at;

        return $this->band;
    }

    /**
     * Not asked by the decider.
     *
     * @param  Person  $person  The person.
     * @param  \DateTimeImmutable  $date  The day.
     *
     * @throws \LogicException Always.
     */
    #[\Override]
    public function getAgeOnDate(Person $person, \DateTimeImmutable $date): ?int
    {
        throw new \LogicException('The decider asks only the band at a moment.');
    }

    /**
     * Not asked by the decider.
     *
     * @param  Person  $person  The person.
     *
     * @throws \LogicException Always.
     */
    #[\Override]
    public function getAge(Person $person): ?int
    {
        throw new \LogicException('The decider asks only the band at a moment.');
    }

    /**
     * Not asked by the decider.
     *
     * @param  Person  $person  The person.
     *
     * @throws \LogicException Always.
     */
    #[\Override]
    public function getBand(Person $person): ?AgeBand
    {
        throw new \LogicException('The decider asks only the band at a moment.');
    }

    /**
     * Not asked by the decider.
     *
     * @throws \LogicException Always.
     */
    #[\Override]
    public function today(): \DateTimeImmutable
    {
        throw new \LogicException('The decider asks only the band at a moment.');
    }

    /**
     * Not asked by the decider.
     *
     * @return list<AgeBand>
     *
     * @throws \LogicException Always.
     */
    #[\Override]
    public function listBands(): array
    {
        throw new \LogicException('The decider asks only the band at a moment.');
    }

    /**
     * Not asked by the decider.
     *
     * @param  Person  $person  The person.
     *
     * @throws \LogicException Always.
     */
    #[\Override]
    public function isKnownAdult(Person $person): bool
    {
        throw new \LogicException('The decider asks only the band at a moment.');
    }

    /**
     * Not asked by the decider.
     *
     * @param  Person  $person  The person.
     *
     * @throws \LogicException Always.
     */
    #[\Override]
    public function isKnownUnder18(Person $person): bool
    {
        throw new \LogicException('The decider asks only the band at a moment.');
    }
}
