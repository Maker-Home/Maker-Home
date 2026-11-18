<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Courses;

use App\Http\Resources\Courses\Course;
use App\Models\Courses\Course as CourseRecord;
use App\Services\Courses\CourseAnswers;
use App\Support\Api\Caller;
use Illuminate\Http\Request;

/**
 * Read a course (docs/design.md EVT-1, AGE-4): its prices, materials fee, length and seats, with a line for every age band as the bands
 * are set now, a band with no line of its own reading alone. A retired course is read too.
 */
final readonly class ReadCourse
{
    /**
     * @param  CourseAnswers  $answers  The answer.
     */
    public function __construct(private CourseAnswers $answers) {}

    /**
     * The course.
     *
     * @param  Request  $request  The request, which names the caller.
     * @param  CourseRecord  $courseId  The course the path names.
     */
    public function __invoke(Request $request, CourseRecord $courseId): Course
    {
        return $this->answers->course($courseId, Caller::of($request));
    }
}
