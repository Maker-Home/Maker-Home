<?php

declare(strict_types=1);

namespace Tests\Support\Access;

use App\Contracts\People\GuardianshipRepository;
use App\Models\People\Person;
use App\Support\Refusal;

/**
 * Guardians for a unit test of the decider: every person has the guardians the test said, none unless it
 * says. Only a person's guardians are answered; any other question fails the test, since the decider asks
 * nothing else.
 */
final class ScriptedGuardianshipRepository implements GuardianshipRepository
{
    /** @var list<Person> The guardians every person has. */
    public array $guardians = [];

    /**
     * The guardians: what the test said.
     *
     * @param  Person  $person  The person.
     * @return list<Person>
     */
    #[\Override]
    public function getGuardians(Person $person): array
    {
        return $this->guardians;
    }

    /**
     * Not asked by the decider.
     *
     * @param  Person  $guardian  The adult.
     * @param  Person  $person  The child.
     *
     * @throws \LogicException Always.
     */
    #[\Override]
    public function add(Person $guardian, Person $person): true|Refusal
    {
        throw new \LogicException('The decider asks only a person\'s guardians.');
    }

    /**
     * Not asked by the decider.
     *
     * @param  Person  $guardian  The payer.
     * @param  Person  $child  The child.
     *
     * @throws \LogicException Always.
     */
    #[\Override]
    public function addPlanChild(Person $guardian, Person $child): true|Refusal
    {
        throw new \LogicException('The decider asks only a person\'s guardians.');
    }

    /**
     * Not asked by the decider.
     *
     * @param  Person  $guardian  The guardian.
     * @param  Person  $person  The child.
     *
     * @throws \LogicException Always.
     */
    #[\Override]
    public function remove(Person $guardian, Person $person): bool
    {
        throw new \LogicException('The decider asks only a person\'s guardians.');
    }

    /**
     * Not asked by the decider.
     *
     * @param  list<Person>  $people  The people.
     * @return array<int, list<Person>>
     *
     * @throws \LogicException Always.
     */
    #[\Override]
    public function getGuardiansByPerson(array $people): array
    {
        throw new \LogicException('The decider asks only a person\'s guardians.');
    }

    /**
     * Not asked by the decider.
     *
     * @param  Person  $guardian  The guardian.
     * @return list<Person>
     *
     * @throws \LogicException Always.
     */
    #[\Override]
    public function getChildren(Person $guardian): array
    {
        throw new \LogicException('The decider asks only a person\'s guardians.');
    }

    /**
     * Not asked.
     *
     * @param  list<Person>  $guardians  The people.
     * @return array<int, list<Person>>
     *
     * @throws \LogicException Always.
     */
    #[\Override]
    public function getChildrenByGuardian(array $guardians): array
    {
        throw new \LogicException('The decider asks only a person\'s guardians.');
    }

    /**
     * Not asked by the decider.
     *
     * @param  Person  $person  The person.
     *
     * @throws \LogicException Always.
     */
    #[\Override]
    public function hasGuardianOnRecord(Person $person): bool
    {
        throw new \LogicException('The decider asks only a person\'s guardians.');
    }
}
