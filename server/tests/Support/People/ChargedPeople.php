<?php

declare(strict_types=1);

namespace Tests\Support\People;

use App\Contracts\People\ContactDetailsCharge;
use App\Models\People\Person;

/**
 * The import source's charge for a test: it is in charge of the people the test names, by row key, and
 * of nobody else.
 */
final readonly class ChargedPeople implements ContactDetailsCharge
{
    /**
     * @param  list<int>  $personKeys  The row keys of the people the import source keeps.
     */
    public function __construct(private array $personKeys) {}

    /**
     * Whether the test named the person.
     *
     * @param  Person  $person  The person.
     */
    #[\Override]
    public function isInChargeElsewhere(Person $person): bool
    {
        return in_array($person->id, $this->personKeys, true);
    }
}
