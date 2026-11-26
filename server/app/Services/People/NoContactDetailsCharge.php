<?php

declare(strict_types=1);

namespace App\Services\People;

use App\Contracts\People\ContactDetailsCharge;
use App\Models\People\Person;

/**
 * Whether the import source is in charge of a person's details, until the imports part binds its own:
 * never, since nothing has been imported.
 */
final readonly class NoContactDetailsCharge implements ContactDetailsCharge
{
    /**
     * Never.
     *
     * @param  Person  $person  The person.
     */
    #[\Override]
    public function isInChargeElsewhere(Person $person): bool
    {
        return false;
    }

    /**
     * Never, since nothing has been imported.
     *
     * @param  Person  $person  The person.
     */
    #[\Override]
    public function lastBroughtAt(Person $person): ?\DateTimeImmutable
    {
        return null;
    }

    /**
     * Nobody.
     *
     * @param  list<Person>  $people  The people.
     * @return array<int, ?\DateTimeImmutable>
     */
    #[\Override]
    public function inChargeElsewhereOfEach(array $people): array
    {
        return [];
    }
}
