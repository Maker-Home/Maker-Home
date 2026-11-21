<?php

declare(strict_types=1);

namespace App\Support\SignIn;

use App\Contracts\Permissions\RecordOfPerson;
use App\Models\People\Person;
use App\Models\SignIn\Client;

/**
 * A registered client as one person has it (docs/design.md API-27): what a path that names a person and
 * then a client resolves the client to, so the permission function finds the caller's relationship to the
 * person whose app data it names, as it does for any record of a person.
 */
final readonly class PersonClient implements RecordOfPerson
{
    /**
     * @param  Person  $person  The person.
     * @param  Client  $client  The client, registered and not removed.
     */
    public function __construct(
        public Person $person,
        public Client $client,
    ) {}

    /**
     * The row key of the person.
     */
    #[\Override]
    public function personKey(): int
    {
        return $this->person->id;
    }
}
