<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Courses;

use App\Models\Courses\Course;
use App\Models\People\Person;
use App\Services\Courses\CourseInstructors;
use App\Support\Api\Caller;
use App\Support\Courses\CourseForAudience;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Take a person off a course's instructors (docs/design.md CERT-11, CERT-9): an admin who manages the
 * course presses Remove on its page. The person's holding of the certification the course names for its
 * teachers ends at once, as a revocation with the reason "Taken off the course's instructors". The caller
 * must be allowed to revoke that certification. The person stays on the classes they are named on. A
 * person not on the list is answered not found.
 */
final readonly class RemoveCourseInstructor
{
    /**
     * @param  CourseInstructors  $instructors  The list.
     */
    public function __construct(private CourseInstructors $instructors) {}

    /**
     * Take them off.
     *
     * @param  Request  $request  The call, which carries no input.
     * @param  Course|CourseForAudience  $courseId  The course the path names.
     * @param  Person  $personId  The person the path names.
     * @return ?Refusal A refusal with code `notFound` for a person not on the list, or `permissionMissing`
     *                  for a caller who may not revoke the certification.
     */
    public function __invoke(Request $request, Course|CourseForAudience $courseId, Person $personId): ?Refusal
    {
        $removed = $this->instructors->remove(Caller::of($request), CourseForAudience::courseOf($courseId), $personId);

        return $removed instanceof Refusal ? $removed : null;
    }
}
