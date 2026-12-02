<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Courses;

use App\Http\Requests\Courses\ReadCourseRequest;
use App\Http\Resources\Courses\Course;
use App\Models\Courses\Course as CourseRecord;
use App\Services\Courses\CourseAnswers;
use App\Services\Includes\IncludeReader;
use App\Support\Api\Caller;
use App\Support\Courses\CourseForAudience;

/**
 * Read a course (docs/design.md EVT-1, AGE-4, EVT-17): its prices, materials fee, length and seats, with a
 * line for every age band as the bands are set now, a band with no line of its own reading alone, its next
 * class and what it is to the caller. A caller who holds the permission for every course reads a retired
 * one too; anyone else reads a course they can come to, and a course for members is refused to a
 * nonmember in the words an event for members gives.
 *
 * A caller names in `include` what to give beside it (API-25, R577, R579): its coming classes, the first page of
 * the list listCourseEvents goes on from. The answer then carries `included`, `includable` and `includeWaiting`.
 * An include the caller may not be given is left out, and the call is never refused for it.
 */
final readonly class ReadCourse
{
    /**
     * @param  CourseAnswers  $answers  The answer.
     * @param  IncludeReader  $includes  Gives the includes named.
     */
    public function __construct(
        private CourseAnswers $answers,
        private IncludeReader $includes,
    ) {}

    /**
     * The course.
     *
     * @param  ReadCourseRequest  $request  The includes named, and the caller.
     * @param  CourseRecord|CourseForAudience  $courseId  The course the path names.
     */
    public function __invoke(ReadCourseRequest $request, CourseRecord|CourseForAudience $courseId): Course
    {
        $caller = Caller::of($request);
        $record = CourseForAudience::courseOf($courseId);
        $course = $this->answers->course($record, $caller);

        return $request->sentInclude() ? $course->withIncluded($this->includes->read($caller, $record, $record->publicId(), $request->includes())) : $course;
    }
}
