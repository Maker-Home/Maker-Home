<?php

declare(strict_types=1);

namespace App\Enums\Sessions;

/**
 * Where a session stands, worked out from the moments it was published and canceled and from its audience (docs/design.md EVT-1, EVT-8, EVT-26). Whether it is over is a fact of its own, by the clock.
 */
enum SessionState: string
{
    /** Not published yet: only the admins see it. */
    case Draft = 'draft';

    /** On the calendar. */
    case Published = 'published';

    /** A private use of an area, which holds the area and is never published. */
    case Private = 'private';

    /** Canceled, with a reason. A canceled session that was published stays on the calendar, marked, until it is over. */
    case Canceled = 'canceled';
}
