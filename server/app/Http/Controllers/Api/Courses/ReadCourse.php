<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Courses;

use App\Enums\Catalogue\RefusalCode;
use App\Http\Requests\Courses\ReadCourseRequest;
use App\Http\Resources\Courses\Course;
use App\Models\Courses\Course as CourseRecord;
use App\Services\Courses\CourseListVisibility;
use App\Services\Courses\CourseResources;
use App\Services\Includes\IncludeReader;
use App\Support\Api\Caller;
use App\Support\Api\ResponseWithheld;
use App\Support\Courses\CourseForAudience;
use App\Support\Refusal;

/**
 * Read a course (docs/design.md EVT-1, AGE-4, EVT-17): its prices, materials fee, length and seats, with a
 * line for every age band as the bands are set now, a band with no line of its own reading alone, its next
 * class and what it is to the caller. A caller who holds the permission for every course reads a retired
 * one too; anyone else reads a course they can come to, and a course for members is refused to a
 * nonmember in the words an event for members gives. Anyone reads a course for everyone, a visitor too, who
 * is given nothing that concerns its instructors (POR-8); a retired course is answered to anyone else as an
 * id that names none.
 *
 * A caller names in `include` what to give beside it (API-25, R577, R579): its coming classes, the first page of
 * the list listCourseEvents goes on from. The answer then carries `included`, `includable` and `includeWaiting`.
 * An include the caller may not be given is left out, and the call is never refused for it.
 */
final readonly class ReadCourse
{
    /**
     * @param  CourseResources  $resources  The answer.
     * @param  IncludeReader  $includes  Gives the includes named.
     * @param  CourseListVisibility  $visibility  Whether the caller reads the course.
     */
    public function __construct(
        private CourseResources $resources,
        private IncludeReader $includes,
        private CourseListVisibility $visibility,
    ) {}

    /**
     * The course.
     *
     * @param  ReadCourseRequest  $request  The includes named, and the caller.
     * @param  CourseRecord|CourseForAudience  $courseId  The course the path names.
     * @return Course|Refusal A refusal with code `audienceExcludes` for a course for members, to a person outside its
     *                        audience, or `permissionMissing` to a caller nobody signed in; `notFound` for a retired course
     *                        to a caller who does not read every course.
     */
    public function __invoke(ReadCourseRequest $request, CourseRecord|CourseForAudience $courseId): Course|Refusal
    {
        $caller = Caller::of($request);
        $reads = $this->visibility->readsCourse($caller, $courseId);
        if ($reads instanceof Refusal) {
            if ($reads->code === RefusalCode::NotFound) {
                ResponseWithheld::mark($request);
            }

            return $reads;
        }
        $record = CourseForAudience::courseOf($courseId);
        $course = $this->resources->course($record, $caller);

        return $request->sentInclude() ? $course->withIncluded($this->includes->read($caller, $record, $record->publicId(), $request->includes())) : $course;
    }
}
