<?php

declare(strict_types=1);

namespace App\Services\People;

use App\Contracts\People\ContactDetailsOwnership;
use App\Models\People\Person;

/**
 * The stand-in for whether the import source is in charge of a person's details where the imports part
 * binds none: never, since nothing is imported.
 */
final readonly class NoContactDetailsOwnership implements ContactDetailsOwnership
{
    /**
     * Never.
     */
    #[\Override]
    public function isManagedExternally(Person $person): bool
    {
        return false;
    }

    /**
     * Never, since nothing is imported.
     */
    #[\Override]
    public function getLastImportedAt(Person $person): ?\DateTimeImmutable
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
    public function getManagedExternallyByPerson(array $people): array
    {
        return [];
    }
}
