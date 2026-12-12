<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Courses;

use App\Http\Requests\Courses\ChangeCourseTextRequest;
use App\Http\Resources\Courses\Course;
use App\Models\Courses\Course as CourseRecord;
use App\Services\Courses\CourseResources;
use App\Services\Courses\Courses;
use App\Support\Api\Caller;
use App\Support\Courses\CourseForAudience;
use App\Support\Refusal;

/**
 * Change the text of a course (docs/design.md EVT-1, EVT-11, POR-12): its description, where what to
 * bring and wear and the materials are written, and nothing else of it, so its name, rules, prices, seats
 * and categories stay as they are. It is the change a person on the course's list of instructors makes of
 * it, beside its picture. The change is made as changeCourse makes it: under the course's lock, audited
 * with who made it, and every class of it still shown is announced as changed, which each place it is
 * posted takes. A retired course's text is still changed, as changeCourse still changes a retired course.
 */
final readonly class ChangeCourseText
{
    /**
     * @param  Courses  $courses  Changes the course.
     * @param  CourseResources  $resources  The answer.
     */
    public function __construct(
        private Courses $courses,
        private CourseResources $resources,
    ) {}

    /**
     * Change it.
     *
     * @param  ChangeCourseTextRequest  $request  The text.
     * @param  CourseRecord|CourseForAudience  $courseId  The course the path names.
     */
    public function __invoke(ChangeCourseTextRequest $request, CourseRecord|CourseForAudience $courseId): Course|Refusal
    {
        $course = $this->courses->change(CourseForAudience::courseOf($courseId), $request->change());

        return $course instanceof Refusal ? $course : $this->resources->course($course, Caller::of($request));
    }
}
