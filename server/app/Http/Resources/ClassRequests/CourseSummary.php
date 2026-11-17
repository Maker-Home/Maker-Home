<?php

declare(strict_types=1);

namespace App\Http\Resources\ClassRequests;

use App\Models\Courses\Course;
use App\Support\PublicId;

/**
 * Enough of a course to name it (docs/design.md EVT-1): its id and its name.
 */
final readonly class CourseSummary
{
    /**
     * @param  PublicId  $id  The course's id.
     * @param  string  $name  Its name.
     */
    public function __construct(
        public PublicId $id,
        public string $name,
    ) {}

    /**
     * The summary of a course.
     *
     * @param  Course  $course  The course.
     */
    public static function of(Course $course): self
    {
        return new self($course->publicId(), $course->name);
    }
}
