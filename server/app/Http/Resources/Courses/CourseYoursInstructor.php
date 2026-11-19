<?php

declare(strict_types=1);

namespace App\Http\Resources\Courses;

/**
 * The caller's own person as an instructor of a course (docs/design.md CERT-11, EVT-41): they are on its
 * list of instructors, and whether they are active for it.
 */
final readonly class CourseYoursInstructor
{
    /**
     * @param  bool  $active  Whether they are active for the course, and so told when it or a class of it needs a teacher.
     */
    public function __construct(
        public bool $active,
    ) {}
}
