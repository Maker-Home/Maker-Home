<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Courses;

use App\Http\Resources\Roles\PersonSummary;
use App\Models\Courses\Course;
use App\Models\People\Person;
use App\Services\Courses\CourseInstructors;
use App\Support\Api\Caller;
use App\Support\Courses\CourseForAudience;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Add a person to a course's instructors (docs/design.md CERT-11, CERT-4): an admin who manages the course
 * presses Add an instructor on its page. It grants the person the certification the course names for its
 * teachers, by hand, and makes that certification first where the course names none yet, named
 * "Instructor: " and the course's name. The caller must be allowed to grant that certification, and to
 * define one where it is yet to be made. A person on the list already is answered as they stand, and
 * nothing changes. A retired course takes no new instructor. It asks a recent reauthentication, as any
 * grant does.
 */
final readonly class AddCourseInstructor
{
    /**
     * @param  CourseInstructors  $instructors  The list.
     */
    public function __construct(private CourseInstructors $instructors) {}

    /**
     * Add them.
     *
     * @param  Request  $request  The call, which carries no input.
     * @param  Course|CourseForAudience  $courseId  The course the path names.
     * @param  Person  $personId  The person the path names.
     * @return PersonSummary|Refusal The person as the list answers them, or a refusal with code
     *                               `permissionMissing` for a caller who may not grant the certification or
     *                               define it, `notGrantedByHand`, `renewalMethodNotAllowed`, or
     *                               `unknownReference` naming `courseId` for a retired course.
     */
    public function __invoke(Request $request, Course|CourseForAudience $courseId, Person $personId): PersonSummary|Refusal
    {
        $added = $this->instructors->add(Caller::of($request), CourseForAudience::courseOf($courseId), $personId);

        return $added instanceof Refusal ? $added : PersonSummary::of($personId);
    }
}
