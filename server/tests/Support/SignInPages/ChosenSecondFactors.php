<?php

declare(strict_types=1);

namespace Tests\Support\SignInPages;

use App\Contracts\People\SecondFactorStates;
use App\Models\People\Person;

/**
 * Second factors as a test chooses them (docs/design.md SEC-2): the people it names have one set up, and
 * nobody else has.
 */
final class ChosenSecondFactors implements SecondFactorStates
{
    /** @var list<int> The row keys of the people who have one. */
    private array $people = [];

    /**
     * Give a person a second factor.
     *
     * @param  Person  $person  The person.
     */
    public function give(Person $person): void
    {
        $this->people[] = $person->id;
    }

    /**
     * Whether the person has one.
     *
     * @param  Person  $person  The person.
     */
    #[\Override]
    public function isSetUp(Person $person): bool
    {
        return in_array($person->id, $this->people, true);
    }

    /**
     * The people the test gave one.
     *
     * @param  list<Person>  $people  The people.
     * @return array<int, true>
     */
    #[\Override]
    public function setUpAmong(array $people): array
    {
        return array_fill_keys(array_values(array_filter(array_map(static fn (Person $person): int => $person->id, $people), fn (int $key): bool => in_array($key, $this->people, true))), true);
    }
}
