<?php

declare(strict_types=1);

namespace App\Enums\EventGround;

/**
 * How an instructor marks a person who came to a class (docs/design.md EVT-10): completed, granted what the
 * course gives when attendance is submitted; or Did not complete, with a note, and granted nothing.
 */
enum CompletionStatus: string
{
    /** Completed the class, and earned the certifications named. */
    case Completed = 'completed';

    /** Came and did not finish: granted nothing, with a note for whoever teaches them next. */
    case Incomplete = 'incomplete';
}
