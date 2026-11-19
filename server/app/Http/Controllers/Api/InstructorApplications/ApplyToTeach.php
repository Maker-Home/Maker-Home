<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\InstructorApplications;

use App\Http\Requests\InstructorApplications\ApplyToTeachRequest;
use App\Http\Resources\InstructorApplications\InstructorApplication;
use App\Models\People\Person;
use App\Services\Events\EventAudiences;
use App\Services\InstructorApplications\InstructorApplicationAnswers;
use App\Services\InstructorApplications\InstructorApplications;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Apply to teach a course (docs/design.md EVT-41): a member, or a person on the list of instructors of a
 * course in use, presses "I can teach that!" on the Teaching page for a course that needs more
 * instructors, and says in a few words what they know of it. The application waits in the queue of
 * instructor applications until an admin who manages events evaluates the person and answers it, and
 * those admins are told of it.
 */
final readonly class ApplyToTeach
{
    /**
     * @param  InstructorApplications  $applications  Makes the application.
     * @param  InstructorApplicationAnswers  $answers  The answer.
     * @param  EventAudiences  $audiences  Whether the caller is a member now.
     */
    public function __construct(
        private InstructorApplications $applications,
        private InstructorApplicationAnswers $answers,
        private EventAudiences $audiences,
    ) {}

    /**
     * Apply.
     *
     * @param  ApplyToTeachRequest  $request  The course and what the person knows of it.
     * @param  Person  $personId  The person the path names, who applies for themselves.
     * @return InstructorApplication|Refusal A refusal: `audienceExcludes` for a person who is not a member
     *                                       and teaches no course in use, or a course for members and a
     *                                       person who is not one; `unknownReference` for a course not
     *                                       offered; `alreadyInstructor` for a person on its list of
     *                                       instructors; `instructorsNotNeeded` for a course that needs
     *                                       no more instructors now; `alreadyApplied` for a second open
     *                                       application for it.
     */
    public function __invoke(ApplyToTeachRequest $request, Person $personId): InstructorApplication|Refusal
    {
        $made = $this->applications->apply($personId, $request->courseId(), $request->note(), $this->audiences->viewerOf(Caller::of($request))->excluded);

        return $made instanceof Refusal ? $made : $this->answers->of([$made])[0];
    }
}
