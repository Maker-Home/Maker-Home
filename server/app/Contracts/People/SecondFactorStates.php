<?php

declare(strict_types=1);

namespace App\Contracts\People;

use App\Models\People\Person;

/**
 * Whether a person has a second factor set up (docs/design.md SEC-2), as their record shows it. The second
 * factor part keeps the factors and binds this; until it does, no second factor can be set up.
 */
interface SecondFactorStates
{
    /**
     * Whether the person has a second factor set up.
     *
     * @param  Person  $person  The person.
     */
    public function isSetUp(Person $person): bool;

    /**
     * Which of some people have a second factor set up, as {@see isSetUp()} answers for one, in a fixed
     * number of reads.
     *
     * @param  list<Person>  $people  The people.
     * @return array<int, true> By the row keys of those who have one.
     */
    public function setUpAmong(array $people): array;
}
