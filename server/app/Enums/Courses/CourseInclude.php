<?php

declare(strict_types=1);

namespace App\Enums\Courses;

use App\Contracts\Includes\RecordIncludeName;

/**
 * The includes of the read of a course (docs/design.md API-25, R577, EVT-1): what a caller may ask for by name in
 * `include`, answered beside the course under `included`. Each is the first page of a list of the course's that
 * has an operation of its own, which goes on from the page's `nextCursor`.
 */
enum CourseInclude: string implements RecordIncludeName
{
    /** The course's coming classes, from today, the soonest first, twenty to a page, as listCourseEvents lists them. */
    case Events = 'events';

    /**
     * The read of a course.
     */
    #[\Override]
    public static function read(): string
    {
        return 'readCourse';
    }
}
