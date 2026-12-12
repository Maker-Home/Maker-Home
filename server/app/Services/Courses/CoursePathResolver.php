<?php

declare(strict_types=1);

namespace App\Services\Courses;

use App\Contracts\PathRecordResolver;
use App\Models\Courses\Course;
use App\Support\Courses\CourseForAudience;

/**
 * Resolves `courseId` in a path (docs/design.md SEC-10, EVT-17): a course, retired or not, by its public
 * id. A course offered is given as {@see CourseForAudience}, which the permission function reaches through
 * `audience` for the people who can come to it; a retired one as its plain record, which only a caller who
 * holds the permission for every course reaches, so a reader by the relationship is answered not found.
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
    public function resolve(string $value, array $resolvedBefore): Course|CourseForAudience|null
    {
        $course = $this->courses->record($value);
        if ($course === null) {
            return null;
        }

        return $course->retired_at === null ? new CourseForAudience($course) : $course;
    }

    /**
     * None: its id is judged as a first record.
     */
    #[\Override]
    public function parentParameter(): ?string
    {
        return null;
    }
}
