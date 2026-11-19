<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\People;

use App\Contracts\People\Guardianships;
use App\Models\People\Person;
use App\Support\Refusal;

/**
 * Put a guardian on a person's record (docs/design.md AGE-8, PRM-15): an adult by a recorded date of
 * birth tied to a person under 18 by their date of birth or the age saved on them. One guardian can have several children, and a
 * child more than one guardian. Tying them again changes nothing.
 */
final readonly class AddGuardian
{
    /**
     * @param  Guardianships  $guardianships  Ties them.
     */
    public function __construct(private Guardianships $guardianships) {}

    /**
     * Tie them.
     *
     * @param  Person  $personId  The child the path named.
     * @param  Person  $guardianPersonId  The guardian the path named.
     * @return ?Refusal A refusal: `sameRecord`, `guardianNotAdult` or `notUnder18`.
     */
    public function __invoke(Person $personId, Person $guardianPersonId): ?Refusal
    {
        $added = $this->guardianships->add($guardianPersonId, $personId);

        return $added instanceof Refusal ? $added : null;
    }
}
