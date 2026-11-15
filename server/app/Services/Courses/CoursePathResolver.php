<?php

declare(strict_types=1);

namespace App\Services\Courses;

use App\Contracts\PathRecordResolver;
use App\Models\Courses\Course;

/**
 * Resolves `courseId` in a path (docs/design.md SEC-10): a course, retired or not, by its public id.
 * Whether the caller may reach it is the permission function's, asked next.
 */
final readonly class CoursePathResolver implements PathRecordResolver
{
    /**
     * @param  Courses  $courses  The courses.
     */
    public function __construct(private Courses $courses) {}

    /**
     * The course an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  Nothing comes before it in a path.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?Course
    {
        return $this->courses->record($value);
    }
}
