<?php

declare(strict_types=1);

namespace Tests\Support\People;

use App\Contracts\People\ContactDetailsOwnership;
use App\Models\People\Person;

/**
 * The import source's charge for a test: it is in charge of the people the test names, by row key, and
 * of nobody else, and last brought each of them at the moment the test gives.
 */
final readonly class ChargedPeople implements ContactDetailsOwnership
{
    /**
     * @param  list<int>  $personKeys  The row keys of the people the import source keeps.
     * @param  ?\DateTimeImmutable  $broughtAt  When it last brought them; null for never.
     */
    public function __construct(private array $personKeys, private ?\DateTimeImmutable $broughtAt = null) {}

    /**
     * Whether the test named the person.
     *
     * @param  Person  $person  The person.
     */
    #[\Override]
    public function isManagedExternally(Person $person): bool
    {
        return in_array($person->id, $this->personKeys, true);
    }

    /**
     * The moment the test gave, for a person the test named.
     *
     * @param  Person  $person  The person.
     */
    #[\Override]
    public function getLastImportedAt(Person $person): ?\DateTimeImmutable
    {
        return $this->isManagedExternally($person) ? $this->broughtAt : null;
    }

    /**
     * The people the test named, each with the moment the test gave.
     *
     * @param  list<Person>  $people  The people.
     * @return array<int, ?\DateTimeImmutable>
     */
    #[\Override]
    public function getManagedExternallyByPerson(array $people): array
    {
        $charged = [];
        foreach ($people as $person) {
            if ($this->isManagedExternally($person)) {
                $charged[$person->id] = $this->broughtAt;
            }
        }

        return $charged;
    }
}
