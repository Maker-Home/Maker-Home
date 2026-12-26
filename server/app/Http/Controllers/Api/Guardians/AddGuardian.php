<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Guardians;

use App\Contracts\People\GuardianshipRepository;
use App\Http\Requests\Guardians\AddGuardianRequest;
use App\Http\Resources\People\Guardian;
use App\Models\People\Person;
use App\Services\People\PersonViews;
use App\Support\Api\Caller;
use App\Support\Api\InputRecords;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Put a guardian on a person's record (AGE-8, PRM-15): an adult by a recorded date of
 * birth tied to a person under 18 by their date of birth or the age saved on them. One guardian can have several children, and a
 * child more than one guardian. Tying them again changes nothing, and answers the guardian again. The guardian is named in the body and
 * asked as the child in the path is: one the caller may not reach is refused as an id of none is. It answers the
 * guardian as the child's record names them.
 */
final readonly class AddGuardian
{
    /**
     * @param  GuardianshipRepository  $guardianships  Ties them.
     * @param  PersonViews  $views  Reads the child's record for the answer.
     */
    public function __construct(
        private GuardianshipRepository $guardianships,
        private PersonViews $views,
    ) {}

    /**
     * Tie them.
     *
     * @param  AddGuardianRequest  $request  The guardian.
     * @param  Person  $personId  The child the path named.
     * @return Guardian|Refusal The guardian as the child's record names them, or a refusal: `permissionMissing` for a guardian the caller may not reach, or an id of
     *                          none to a caller who may not reach every person; `notFound` for an id of none to one
     *                          who may; `sameRecord`, `guardianNotAdult` or `notUnder18`.
     */
    public function __invoke(AddGuardianRequest $request, Person $personId): Guardian|Refusal
    {
        $guardian = InputRecords::of($request)->one('guardianPersonId', Person::class);
        if (! $guardian instanceof Person) {
            return StandardRefusals::notFound();
        }
        $added = $this->guardianships->add($guardian, $personId);
        if ($added instanceof Refusal) {
            return $added;
        }
        foreach ($this->views->of($personId, Caller::of($request))->guardians as $named) {
            if ($named->person->id === $guardian->id) {
                return Guardian::of($named);
            }
        }

        // The caller reached the guardian as a record of the path, so the child's record names them; where it does not, the answer is their id and name alone.
        return new Guardian($guardian->publicId(), $guardian->display_name, null, null);
    }
}
