<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Courses;

use App\Http\Requests\Courses\AddCourseInstructorRequest;
use App\Http\Resources\Courses\CourseInstructor;
use App\Models\Courses\Course;
use App\Models\People\Person;
use App\Services\Courses\CourseInstructors;
use App\Services\Permissions\RecordPermissions;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Courses\CourseForAudience;
use App\Support\Refusal;

/**
 * Add a person to a course's instructors (docs/design.md CERT-11, CERT-4): an admin who manages the course
 * presses Add an instructor on its page. It grants the person the certification the course names for its
 * teachers, by hand, and makes that certification first where the course names none yet, named
 * "Instructor: " and the course's name. The caller must be allowed to grant that certification, and to
 * define one where it is yet to be made. A person added is active for the course at once. A person on
 * the list already is answered as they stand, active or not, and nothing changes. The person is named in the
 * body and asked as a record of the path is, and given only to a caller who may see their name: any other is
 * refused exactly as an id that names nobody is refused them (SEC-10, R129). A retired course takes no new instructor. It asks a recent reauthentication, as any
 * grant does.
 */
final readonly class AddCourseInstructor
{
    /**
     * @param  CourseInstructors  $instructors  The list.
     * @param  RecordPermissions  $records  Asks of the person what a record of the path is asked.
     */
    public function __construct(
        private CourseInstructors $instructors,
        private RecordPermissions $records,
    ) {}

    /**
     * Add them.
     *
     * @param  AddCourseInstructorRequest  $request  The person.
     * @param  Course|CourseForAudience  $courseId  The course the path names.
     * @return CourseInstructor|Refusal The person as the list answers them, or a refusal with code
     *                                  `permissionMissing` for a person the caller may not reach, and for an
     *                                  id of no person to a caller who may not reach every person, `notFound`
     *                                  for an id of no person to one who may,
     *                                  `permissionMissing` for a caller who may not grant the certification or
     *                                  define it, `notGrantedByHand`, `renewalMethodNotAllowed`, `ownRecord`
     *                                  or `permissionNotHeld` for a certification that carries permissions
     *                                  the caller may not grant (PRM-7), or
     *                                  `unknownReference` naming `courseId` for a retired course.
     */
    public function __invoke(AddCourseInstructorRequest $request, Course|CourseForAudience $courseId): CourseInstructor|Refusal
    {
        $person = $this->records->fromBody($request, 'personId', $request->personId(), aboutPerson: true);
        if ($person instanceof Refusal) {
            return $person;
        }
        if (! $person instanceof Person) {
            return StandardRefusals::notFound();
        }
        $course = CourseForAudience::courseOf($courseId);
        $added = $this->instructors->add(Caller::of($request), $course, $person);

        return $added instanceof Refusal ? $added : CourseInstructor::of($person, $this->instructors->activeOf($course, [$person]) !== []);
    }
}
