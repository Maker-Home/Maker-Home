<?php

declare(strict_types=1);

namespace App\Services\People;

use App\Contracts\People\SecondFactorStates;
use App\Models\People\Person;

/**
 * Whether a person has a second factor set up, until the second factor part binds its own: nobody has,
 * since none can be set up yet.
 */
final readonly class NoSecondFactors implements SecondFactorStates
{
    /**
     * Never.
     *
     * @param  Person  $person  The person.
     */
    #[\Override]
    public function isSetUp(Person $person): bool
    {
        return false;
    }
}
