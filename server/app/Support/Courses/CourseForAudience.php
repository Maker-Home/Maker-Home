<?php

declare(strict_types=1);

namespace App\Support\Courses;

use App\Contracts\Permissions\AudienceRecord;
use App\Contracts\Permissions\InstructedCourseRecord;
use App\Models\Courses\Course;
use App\Services\Courses\CoursePathResolver;
use App\Support\PeopleSets\PeopleSetChoice;

/**
 * A course that is offered, as a path names it (docs/design.md EVT-17, EVT-1, EVT-2): a record for the
 * people who can come to it, which the permission function reaches through `audience` for a caller among
 * them, by the key `events.course.view`. A course for everyone is for every person signed in, and a
 * course for members for the members, the one set the events for members are for. A retired course is
 * named by its plain record instead ({@see CoursePathResolver}), which no relationship reaches.
 */
final readonly class CourseForAudience implements AudienceRecord, InstructedCourseRecord
{
    /**
     * @param  Course  $course  The course, not retired.
     */
    public function __construct(public Course $course) {}

    /**
     * The people the course is for: null for every person signed in, or the members.
     */
    #[\Override]
    public function audience(): ?PeopleSetChoice
    {
        return (new CoursesFor($this->course->audience))->audience();
    }

    /**
     * The course itself, whose list of instructors schedules its classes (EVT-11).
     */
    #[\Override]
    public function instructedCourseKey(): int
    {
        return $this->course->id;
    }

    /**
     * The course, whichever way a path named it.
     *
     * @param  Course|self  $named  What the path's `courseId` was resolved to.
     */
    public static function courseOf(Course|self $named): Course
    {
        return $named instanceof self ? $named->course : $named;
    }
}
