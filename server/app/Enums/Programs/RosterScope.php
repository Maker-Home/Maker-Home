<?php

declare(strict_types=1);

namespace App\Enums\Programs;

/**
 * Whom a program's instructors see (docs/design.md EVT-1): the people registered for the sessions they
 * teach, or with it the members in good standing who have not completed the program. It is the program's,
 * the same for every session of it and every instructor of it.
 */
enum RosterScope: string
{
    /** The people registered for the sessions an instructor teaches. A new program starts here. */
    case Registered = 'registered';

    /**
     * The people registered for the sessions an instructor teaches, and, for an instructor on the program's
     * list of instructors, every member in good standing who does not hold every certification the program
     * grants. A program that grants none reads as `registered`.
     */
    case NotCompleted = 'notCompleted';
}
