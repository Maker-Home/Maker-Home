<?php

declare(strict_types=1);

namespace App\Contracts\Permissions;

use App\Models\Courses\Course;
use App\Models\People\Person;
use App\Support\Api\Caller;
use App\Support\Courses\EditableFieldItem;
use App\Support\Permissions\CourseFieldAccess;

/**
 * Which of a person's fields a caller may set as their instructor through a course (docs/design.md EVT-1,
 * MEM-13, PRM-5), as the permission function answers it, the one decider: the person is the caller's
 * student through a course, the course lists the field, the caller is on its list of instructors, and
 * holds `members.courseField.edit` within it, live. Every use asks it here: the read of the fields, the set
 * of the private photo and the set of the other fields. Which items of one course's list a caller may set
 * for a person, by teaching them or by the field's own set, is asked here too, by the read that names the
 * course and by the set through it, so the two never disagree.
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
    public function getCourseFieldAccess(Caller $caller, Person $person, ?int $courseKey = null): CourseFieldAccess;

    /**
     * The items of one course's list that the caller may set for the person now, in the list's order: each
     * one the caller sets as the person's instructor through the course ({@see getCourseFieldAccess()}), and each
     * one the caller sets by the field's own set for every person, where they see the class of its value
     * (the private photo is given to whoever may set it). Nothing for a retired course, a course that lists
     * nothing or the caller's own record, which for a key is its maker's; nothing by the field's own set
     * from a course the caller may not read. Asking stamps no holding by the field's own set and notes
     * nothing of it.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Person  $person  The person.
     * @param  Course  $course  The course.
     */
    public function getSettableAccess(Caller $caller, Person $person, Course $course): CourseFieldAccess;

    /**
     * What the set through a course takes, as {@see getSettableAccess()} answers: where it gives every item
     * sent, the set is a use, so the course is noted for the request's writes and each item given by the
     * field's own set stamps the holdings that give that set; where it refuses one, nothing more.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Person  $person  The person.
     * @param  Course  $course  The course.
     * @param  list<EditableFieldItem>  $items  The items sent.
     */
    public function getTakenAccess(Caller $caller, Person $person, Course $course, array $items): CourseFieldAccess;
}
