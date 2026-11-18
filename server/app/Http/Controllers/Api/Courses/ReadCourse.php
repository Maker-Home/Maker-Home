<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Courses;

use App\Http\Resources\Courses\Course;
use App\Models\Courses\Course as CourseRecord;
use App\Services\Courses\CourseAnswers;
use App\Support\Api\Caller;
use App\Support\Courses\CourseForAudience;
use Illuminate\Http\Request;

/**
 * Read a course (docs/design.md EVT-1, AGE-4, EVT-17): its prices, materials fee, length and seats, with a
 * line for every age band as the bands are set now, a band with no line of its own reading alone, its next
 * class and what it is to the caller. A caller who holds the permission for every course reads a retired
 * one too; anyone else reads a course they can come to, and a course for members is refused to a
 * nonmember in the words an event for members gives.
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
     * @param  CourseRecord|CourseForAudience  $courseId  The course the path names.
     */
    public function __invoke(Request $request, CourseRecord|CourseForAudience $courseId): Course
    {
        return $this->answers->course(CourseForAudience::courseOf($courseId), Caller::of($request));
    }
}
