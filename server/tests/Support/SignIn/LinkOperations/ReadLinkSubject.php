<?php

declare(strict_types=1);

namespace Tests\Support\SignIn\LinkOperations;

use App\Models\People\Person;

/**
 * Read a person a link's token may reach: a stand-in for an operation of a link's scope that names its
 * subject in the path.
 */
final readonly class ReadLinkSubject
{
    /**
     * The person the path named, by id alone.
     *
     * @param  Person  $personId  The person.
     */
    public function __invoke(Person $personId): LinkSubjectAnswer
    {
        return new LinkSubjectAnswer($personId->publicId());
    }
}
