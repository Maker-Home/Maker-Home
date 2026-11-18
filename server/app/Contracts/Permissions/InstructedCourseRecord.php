<?php

declare(strict_types=1);

namespace App\Contracts\Permissions;

use App\Contracts\EventGround\CourseInstructorList;

/**
 * A record reached by the people on the list of instructors of the course it is (docs/design.md EVT-11,
 * CERT-11, PRM-15): a course. Who is on the list is the courses part's to say ({@see CourseInstructorList}),
 * read each time it is asked, so a person taken off the list, or whose holding has ended, reaches it no
 * more at once. The permission function answers the relationship `courseInstructor` for a caller on it,
 * with their roles' powers live.
 */
interface InstructedCourseRecord
{
    /**
     * The row key of the course the record is.
     */
    public function instructedCourseKey(): int;
}
