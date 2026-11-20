<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Courses;

use App\Models\Courses\Course as CourseRecord;
use App\Services\Courses\CoursePictures;
use App\Support\Courses\CourseForAudience;
use App\Support\Refusal;

/**
 * Remove a course's picture (docs/design.md EVT-1, EVT-38): its file, then its record, so no class of it
 * shows one. Its address is not found from then on. A retired course's is removed too. Each class of it
 * still shown is announced as changed.
 */
final readonly class RemoveCoursePicture
{
    /**
     * @param  CoursePictures  $pictures  Removes the picture.
     */
    public function __construct(private CoursePictures $pictures) {}

    /**
     * Remove it.
     *
     * @param  CourseRecord|CourseForAudience  $courseId  The course the path names.
     * @return Refusal|null A refusal with code `notFound` where the course has no picture.
     */
    public function __invoke(CourseRecord|CourseForAudience $courseId): ?Refusal
    {
        $removed = $this->pictures->remove(CourseForAudience::courseOf($courseId));

        return $removed instanceof Refusal ? $removed : null;
    }
}
