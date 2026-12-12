<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Guardians;

use App\Contracts\People\GuardianshipRepository;
use App\Models\People\Person;

/**
 * Take a guardian off a person's record (docs/design.md AGE-8). Taking off one who is not on it changes
 * nothing.
 */
final readonly class RemoveGuardian
{
    /**
     * @param  GuardianshipRepository  $guardianships  Unties them.
     */
    public function __construct(private GuardianshipRepository $guardianships) {}

    /**
     * Untie them.
     *
     * @param  Person  $personId  The child the path named.
     * @param  Person  $guardianPersonId  The guardian the path named.
     */
    public function __invoke(Person $personId, Person $guardianPersonId): null
    {
        $this->guardianships->remove($guardianPersonId, $personId);

        return null;
    }
}
