<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Programs;

use App\Models\People\Person;
use App\Models\Programs\Program;
use App\Services\Programs\ClassOnly;
use App\Services\Programs\ProgramInstructors;
use App\Support\Api\Caller;
use App\Support\Programs\ProgramForAudience;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Take a person off a program's instructors (docs/design.md CERT-11, CERT-9): an admin who manages the
 * program presses Remove on its page. The person's holding of the certification the program names for its
 * teachers ends at once, as a revocation with the reason "Taken off the program's instructors". The caller
 * must be allowed to revoke that certification. The person stays on the sessions they are named on. A
 * person not on the list is answered not found. A program of type event has no instructors, and is refused
 * (EVT-1).
 */
final readonly class RemoveProgramInstructor
{
    /**
     * @param  ProgramInstructors  $instructors  The list.
     */
    public function __construct(private ProgramInstructors $instructors) {}

    /**
     * Take them off.
     *
     * @param  Request  $request  The call, which carries no input.
     * @param  Program|ProgramForAudience  $programId  The program the path names.
     * @param  Person  $personId  The person the path names.
     * @return ?Refusal A refusal with code `notFound` for a person not on the list, or `permissionMissing`
     *                  for a caller who may not revoke the certification, `notAClass` for a program of type event.
     */
    public function __invoke(Request $request, Program|ProgramForAudience $programId, Person $personId): ?Refusal
    {
        $program = ProgramForAudience::programOf($programId);
        $notAClass = ClassOnly::ofProgram($program);
        if ($notAClass !== null) {
            return $notAClass;
        }
        $removed = $this->instructors->remove(Caller::of($request), $program, $personId);

        return $removed instanceof Refusal ? $removed : null;
    }
}
