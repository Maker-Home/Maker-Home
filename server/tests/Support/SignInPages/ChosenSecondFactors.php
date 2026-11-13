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
}
