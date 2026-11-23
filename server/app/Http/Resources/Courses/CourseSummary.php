<?php

declare(strict_types=1);

namespace App\Http\Resources\Courses;

use App\Models\Courses\Course;
use App\Support\PublicId;

/**
 * A course named in another record's answer: a course a member completed, in their website directory entry
 * (docs/design.md DIR-1), the course that grants or refreshes a certification (CERT-1), the course a class
 * request asks for (EVT-17). Its id and its name together.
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
     * The summary of a course; null for none.
     *
     * @param  ?Course  $course  The course, saved; null for none.
     */
    public static function of(?Course $course): ?self
    {
        return $course === null ? null : new self($course->publicId(), $course->name);
    }
}
