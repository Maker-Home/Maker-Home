<?php

declare(strict_types=1);

namespace App\Enums\Courses;

/**
 * Whom a course's instructors see (docs/design.md EVT-1): the people registered for the classes they
 * teach, or with it the members in good standing who have not completed the course. It is the course's,
 * the same for every class of it and every instructor of it.
 */
enum RosterScope: string
{
    /** The people registered for the classes an instructor teaches. A new course starts here. */
    case Registered = 'registered';

    /**
     * The people registered for the classes an instructor teaches, and, for an instructor on the course's
     * list of instructors, every member in good standing who does not hold every certification the course
     * grants. A course that grants none reads as `registered`.
     */
    case NotCompleted = 'notCompleted';
}
