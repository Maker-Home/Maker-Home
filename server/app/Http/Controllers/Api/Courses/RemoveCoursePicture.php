<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Courses;

use App\Http\Resources\Courses\Course;
use App\Models\Courses\Course as CourseRecord;
use App\Services\Courses\CoursePictures;
use App\Services\Courses\CourseResources;
use App\Support\Api\Caller;
use App\Support\Courses\CourseForAudience;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Remove a course's picture (docs/design.md EVT-1, EVT-38): its file, then its record, so no class of it
 * shows one. Its address is not found from then on. A retired course's is removed too. Each class of it
 * still shown is announced as changed. The answer is the course as its read gives it to the caller, with its
 * new tag.
 */
final readonly class RemoveCoursePicture
{
    /**
     * @param  CoursePictures  $pictures  Removes the picture.
     * @param  CourseResources  $resources  The course as its read gives it to the caller.
     */
    public function __construct(
        private CoursePictures $pictures,
        private CourseResources $resources,
    ) {}

    /**
     * Remove it.
     *
     * @param  Request  $request  The request, which names the caller.
     * @param  CourseRecord|CourseForAudience  $courseId  The course the path names.
     * @return Course|Refusal A refusal with code `notFound` where the course has no picture.
     */
    public function __invoke(Request $request, CourseRecord|CourseForAudience $courseId): Course|Refusal
    {
        $course = CourseForAudience::courseOf($courseId);
        $removed = $this->pictures->remove($course);

        return $removed instanceof Refusal ? $removed : $this->resources->course($course->refresh(), Caller::of($request));
    }
}
