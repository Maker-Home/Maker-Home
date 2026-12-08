<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Courses;

use App\Http\Requests\Courses\ChangeCourseInstructorRequest;
use App\Http\Resources\Courses\CourseInstructor;
use App\Models\Courses\Course;
use App\Models\People\Person;
use App\Services\Courses\CourseInstructors;
use App\Support\Courses\CourseForAudience;
use App\Support\Refusal;

/**
 * Mark an instructor of a course active or not active for it (docs/design.md CERT-11): Pause my teaching
 * and Resume my teaching on the Classes page for oneself, and Pause teaching and Resume teaching on the
 * course's admin page for anyone. An
 * instructor marks themselves, while their second factor is live, and an admin who manages events marks
 * anyone on the list. Left out, or as it stands already, nothing changes. It announces nothing and tells
 * nobody. A person the caller may not read is refused exactly as an id that names nobody is
 * refused them (SEC-10); a person not on the list is answered not found.
 */
final readonly class ChangeCourseInstructor
{
    /**
     * @param  CourseInstructors  $instructors  The list.
     */
    public function __construct(private CourseInstructors $instructors) {}

    /**
     * Mark them.
     *
     * @param  ChangeCourseInstructorRequest  $request  Whether they are to be active.
     * @param  Course|CourseForAudience  $courseId  The course the path names.
     * @param  Person  $personId  The person the path names.
     * @return CourseInstructor|Refusal The person as the list now answers them, or a refusal with code
     *                                  `notFound` for a person not on the list.
     */
    public function __invoke(ChangeCourseInstructorRequest $request, Course|CourseForAudience $courseId, Person $personId): CourseInstructor|Refusal
    {
        $active = $this->instructors->change(CourseForAudience::courseOf($courseId), $personId, $request->active());

        return $active instanceof Refusal ? $active : CourseInstructor::of($personId, $active);
    }
}
