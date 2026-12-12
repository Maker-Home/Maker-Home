<?php

declare(strict_types=1);

namespace App\Services\Courses;

use App\Contracts\PathRecordResolver;
use App\Models\Courses\Course;
use App\Support\Courses\CourseForAudience;
use App\Support\Courses\CoursePictureInPath;

/**
 * Resolves `coursePictureId` in a path (docs/design.md SEC-10, EVT-1, EVT-38): the picture the course that
 * comes before it in the path has now, by its public id, so one course's path never reaches another's
 * picture, and a picture since replaced or removed is not found. It is reached as its course is
 * ({@see CoursePictureInPath}); whether the caller may reach it is the operation's to answer, asked next.
 */
final readonly class CoursePicturePathResolver implements PathRecordResolver
{
    /**
     * @param  CoursePictures  $pictures  The pictures.
     */
    public function __construct(private CoursePictures $pictures) {}

    /**
     * The picture an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  The course, which comes before it in the path.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?CoursePictureInPath
    {
        $named = $resolvedBefore['courseId'] ?? null;
        if (! $named instanceof Course && ! $named instanceof CourseForAudience) {
            return null;
        }
        $course = CourseForAudience::courseOf($named);
        $picture = $this->pictures->find($course->id, $value);

        return $picture === null ? null : new CoursePictureInPath($picture, $course);
    }

    /**
     * The record it is a part of: it narrows to the `courseId` before it, and answers another's as none.
     */
    #[\Override]
    public function parentParameter(): string
    {
        return 'courseId';
    }
}
