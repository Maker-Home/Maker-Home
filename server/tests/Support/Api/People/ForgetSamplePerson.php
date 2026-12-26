<?php

declare(strict_types=1);

namespace Tests\Support\Api\People;

use App\Models\People\Person;

/**
 * A write about the person its path names that answers no body, for the route walk's census of
 * operations that name a person: declared on a route that does not say it names that person.
 *
 * It exists only for the tests.
 */
final readonly class ForgetSamplePerson
{
    /**
     * Nothing to say.
     *
     * @param  Person  $personId  The person the path named.
     */
    public function __invoke(Person $personId): null
    {
        return null;
    }
}
