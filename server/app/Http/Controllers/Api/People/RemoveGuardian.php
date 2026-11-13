<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\People;

use App\Contracts\People\Guardianships;
use App\Models\People\Person;

/**
 * Take a guardian off a person's record (docs/design.md AGE-8). Taking off one who is not on it changes
 * nothing.
 */
final readonly class RemoveGuardian
{
    /**
     * @param  Guardianships  $guardianships  Unties them.
     */
    public function __construct(private Guardianships $guardianships) {}

    /**
     * Untie them.
     *
     * @param  Person  $personId  The young person the path named.
     * @param  Person  $guardianPersonId  The guardian the path named.
     */
    public function __invoke(Person $personId, Person $guardianPersonId): null
    {
        $this->guardianships->remove($guardianPersonId, $personId);

        return null;
    }
}
