<?php

declare(strict_types=1);

namespace App\Http\Resources\Certifications;

use App\Models\Courses\Course;
use App\Support\PublicId;

/**
 * A course named in a certification's answer (docs/design.md CERT-1, EVT-1), as the course that grants it
 * or the one that refreshes it: its id and its name together.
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
