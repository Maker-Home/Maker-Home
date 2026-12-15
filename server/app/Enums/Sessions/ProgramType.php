<?php

declare(strict_types=1);

namespace App\Enums\Sessions;

/**
 * The type of a program, set when it is made and never changed (docs/design.md EVT-1): a class, which has
 * instructors, a pay arrangement, the certifications it grants and requires and reviews, or an event, which
 * has none of those.
 */
enum ProgramType: string
{
    /** A class: what is taught. */
    case ClassProgram = 'class';

    /** An event: an open night, a meetup, a workday. */
    case EventProgram = 'event';
}
