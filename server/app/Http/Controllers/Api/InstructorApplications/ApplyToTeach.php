<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\InstructorApplications;

use App\Http\Requests\InstructorApplications\ApplyToTeachRequest;
use App\Http\Resources\InstructorApplications\InstructorApplication;
use App\Models\People\Person;
use App\Services\InstructorApplications\InstructorApplicationResources;
use App\Services\InstructorApplications\InstructorApplications;
use App\Services\Sessions\ProgramAudiences;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Apply to teach a program (docs/design.md EVT-41): a member, or a person on the list of instructors of a
 * program in use, chooses a program on the Teaching page from "Interested in teaching a program", any program
 * not retired, and says in a few words what they know of it. The application waits on the list of
 * instructor applications until an admin who manages events evaluates the person and answers it, and
 * those admins are told of it.
 */
final readonly class ApplyToTeach
{
    /**
     * @param  InstructorApplications  $applications  Makes the application.
     * @param  InstructorApplicationResources  $resources  The answer.
     * @param  ProgramAudiences  $audiences  Whether the caller is a member now.
     */
    public function __construct(
        private InstructorApplications $applications,
        private InstructorApplicationResources $resources,
        private ProgramAudiences $audiences,
    ) {}

    /**
     * Apply.
     *
     * @param  ApplyToTeachRequest  $request  The program and what the person knows of it.
     * @param  Person  $personId  The person the path names, who applies for themselves.
     * @return InstructorApplication|Refusal A refusal: `audienceExcludes` for a person who is not a member
     *                                       and teaches no program in use, or a program for members and a
     *                                       person who is not one; `unknownReference` for a program not
     *                                       offered; `alreadyInstructor` for a person on its list of
     *                                       instructors; `alreadyApplied` for a second open application
     *                                       for it.
     */
    public function __invoke(ApplyToTeachRequest $request, Person $personId): InstructorApplication|Refusal
    {
        $made = $this->applications->apply($personId, $request->programId(), $request->note(), $this->audiences->viewerOf(Caller::of($request))->excluded);

        return $made instanceof Refusal ? $made : $this->resources->of([$made])[0];
    }
}
