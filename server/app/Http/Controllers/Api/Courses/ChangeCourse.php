<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Courses;

use App\Http\Requests\Courses\ChangeCourseRequest;
use App\Http\Resources\Courses\Course;
use App\Models\Courses\Course as CourseRecord;
use App\Services\Courses\CourseAnswers;
use App\Services\Courses\Courses;
use App\Support\Refusal;

/**
 * Change a course (docs/design.md EVT-1, EVT-5, AGE-4, PRM-13): only what is sent changes, a default sent
 * as null is taken away, and the lines, where sent, replace the course's whole. Each change of a line is
 * in the audit trail like any other. No class already made from the course changes: it took the course's
 * facts as its own when it was made.
 */
final readonly class ChangeCourse
{
    /**
     * @param  Courses  $courses  The courses.
     * @param  CourseAnswers  $answers  The answer.
     */
    public function __construct(
        private Courses $courses,
        private CourseAnswers $answers,
    ) {}

    /**
     * Change it.
     *
     * @param  ChangeCourseRequest  $request  What changes.
     * @param  CourseRecord  $courseId  The course the path names.
     * @return Course|Refusal A refusal: `currencyRefused` naming the price in another currency than the
     *                        organization's; `ageBandUnknown` naming `ageLines` for a line of an age that
     *                        starts no band.
     */
    public function __invoke(ChangeCourseRequest $request, CourseRecord $courseId): Course|Refusal
    {
        $course = $this->courses->change($courseId, $request->change());

        return $course instanceof Refusal ? $course : $this->answers->course($course);
    }
}
