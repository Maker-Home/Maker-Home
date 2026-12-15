<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Programs;

use App\Http\Requests\Programs\ChangeProgramInstructorRequest;
use App\Http\Resources\Programs\ProgramInstructor;
use App\Models\People\Person;
use App\Models\Programs\Program;
use App\Services\Programs\ClassOnly;
use App\Services\Programs\ProgramInstructors;
use App\Support\Programs\ProgramForAudience;
use App\Support\Refusal;

/**
 * Mark an instructor of a program active or not active for it (docs/design.md CERT-11): Pause my teaching
 * and Resume my teaching on the Teaching page for oneself, and Pause teaching and Resume teaching on the
 * program's admin page for anyone. An
 * instructor marks themselves, while their second factor is live, and an admin who manages events marks
 * anyone on the list. Left out, or as it stands already, nothing changes. It announces nothing and tells
 * nobody. A person the caller may not read is refused exactly as an id that names nobody is
 * refused them (SEC-10); a person not on the list is answered not found.
 */
final readonly class ChangeProgramInstructor
{
    /**
     * @param  ProgramInstructors  $instructors  The list.
     */
    public function __construct(private ProgramInstructors $instructors) {}

    /**
     * Mark them.
     *
     * @param  ChangeProgramInstructorRequest  $request  Whether they are to be active.
     * @param  Program|ProgramForAudience  $programId  The program the path names.
     * @param  Person  $personId  The person the path names.
     * @return ProgramInstructor|Refusal The person as the list now answers them, or a refusal with code
     *                                   `notFound` for a person not on the list.
     */
    public function __invoke(ChangeProgramInstructorRequest $request, Program|ProgramForAudience $programId, Person $personId): ProgramInstructor|Refusal
    {
        $notAClass = ClassOnly::ofProgram(ProgramForAudience::programOf($programId));
        if ($notAClass !== null) {
            return $notAClass;
        }
        $active = $this->instructors->change(ProgramForAudience::programOf($programId), $personId, $request->active());

        return $active instanceof Refusal ? $active : ProgramInstructor::of($personId, $active);
    }
}
