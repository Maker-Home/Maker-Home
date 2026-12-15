<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Programs;

use App\Http\Requests\Programs\AddProgramInstructorRequest;
use App\Http\Resources\Programs\ProgramInstructor;
use App\Models\People\Person;
use App\Models\Programs\Program;
use App\Services\Programs\ClassOnly;
use App\Services\Programs\ProgramInstructors;
use App\Support\Api\Caller;
use App\Support\Api\InputRecords;
use App\Support\Api\StandardRefusals;
use App\Support\Programs\ProgramForAudience;
use App\Support\Refusal;

/**
 * Add a person to a program's instructors (docs/design.md CERT-11, CERT-4): an admin who manages the program
 * presses Add an instructor on its page. It grants the person the certification the program names for its
 * teachers, by hand, and makes that certification first where the program names none yet, named
 * "Instructor: " and the program's name. The caller must be allowed to grant that certification, and to
 * define one where it is yet to be made. A person added is active for the program at once. A person on
 * the list already is answered as they stand, active or not, and nothing changes. The person is named in the
 * body and asked as a record of the path is, and given only to a caller who may read the person: any other is
 * refused exactly as an id that names nobody is refused them (SEC-10, R129). A retired program takes no new instructor. It asks a recent reauthentication, as any
 * grant does.
 */
final readonly class AddProgramInstructor
{
    /**
     * @param  ProgramInstructors  $instructors  The list.
     */
    public function __construct(
        private ProgramInstructors $instructors,
    ) {}

    /**
     * Add them.
     *
     * @param  AddProgramInstructorRequest  $request  The person.
     * @param  Program|ProgramForAudience  $programId  The program the path names.
     * @return ProgramInstructor|Refusal The person as the list answers them, or a refusal with code
     *                                   `permissionMissing` for a person the caller may not reach, and for an
     *                                   id of no person to a caller who may not reach every person, `notFound`
     *                                   for an id of no person to one who may,
     *                                   `permissionMissing` for a caller who may not grant the certification or
     *                                   define it, `renewalMethodNotAllowed`, `ownRecord`
     *                                   or `permissionNotHeld` for a certification that carries permissions
     *                                   the caller may not grant (PRM-7), or
     *                                   `unknownReference` naming `programId` for a retired program.
     */
    public function __invoke(AddProgramInstructorRequest $request, Program|ProgramForAudience $programId): ProgramInstructor|Refusal
    {
        $notAClass = ClassOnly::ofProgram(ProgramForAudience::programOf($programId));
        if ($notAClass !== null) {
            return $notAClass;
        }
        $person = InputRecords::of($request)->one('personId', Person::class);
        if (! $person instanceof Person) {
            return StandardRefusals::notFound();
        }
        $program = ProgramForAudience::programOf($programId);
        $added = $this->instructors->add(Caller::of($request), $program, $person);

        return $added instanceof Refusal ? $added : ProgramInstructor::of($person, $this->instructors->activeOf($program, [$person]) !== []);
    }
}
