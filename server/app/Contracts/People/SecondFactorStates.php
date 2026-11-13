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
}
