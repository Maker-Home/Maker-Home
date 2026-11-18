<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Courses;

use App\Http\Resources\Courses\Course;
use App\Models\Courses\Course as CourseRecord;
use App\Services\Courses\CourseAnswers;
use App\Services\Courses\Courses;
use App\Support\Api\Caller;
use Illuminate\Http\Request;

/**
 * Retire a course (docs/design.md EVT-1): it is listed no more and offered to no new class, and it is
 * kept, with its lines, for the classes that name it. A course retired already is answered as it is.
 */
final readonly class RetireCourse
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
     * Retire it.
     *
     * @param  Request  $request  The request, which names the caller.
     * @param  CourseRecord  $courseId  The course the path names.
     */
    public function __invoke(Request $request, CourseRecord $courseId): Course
    {
        return $this->answers->course($this->courses->retire($courseId), Caller::of($request));
    }
}
