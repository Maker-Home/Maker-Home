<?php

declare(strict_types=1);

namespace App\Enums\Sessions;

/**
 * How an instructor marks a person who came to a session (docs/design.md EVT-10): completed, granted what the
 * program gives when attendance is submitted; or Did not complete, with a note, and granted nothing.
 */
enum CompletionStatus: string
{
    /** Completed the session, and earned the certifications named. */
    case Completed = 'completed';

    /** Came and did not finish: granted nothing, with a note for whoever teaches them next. */
    case Incomplete = 'incomplete';
}
