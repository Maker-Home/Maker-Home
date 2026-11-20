<?php

declare(strict_types=1);

namespace App\Contracts\Permissions;

use App\Models\People\Person;
use App\Support\Api\Caller;
use App\Support\Permissions\CourseFieldReach;

/**
 * Which of a person's fields a caller may set as their instructor through a course (docs/design.md EVT-1,
 * MEM-13, PRM-5), as the permission function answers it, the one decider: the person is the caller's
 * student through a course, the course lists the field, the caller is on its list of instructors, and
 * holds `members.courseField.set` within it, live. Every use asks it here: the read of the fields, the set
 * of the private photo and the set of the other fields.
 */
interface CourseFieldDecider
{
    /**
     * What the caller may set of the person through courses, and so read: nothing for their own record, a
     * key, a token issued for one record, or while their roles' powers are not live. A yes stamps the
     * holdings it used and notes the courses for the audit of the request's writes.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Person  $person  The person.
     * @param  ?int  $courseKey  Through this course alone; null for any.
     */
    public function courseFields(Caller $caller, Person $person, ?int $courseKey = null): CourseFieldReach;
}
