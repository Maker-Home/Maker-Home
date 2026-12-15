<?php

declare(strict_types=1);

namespace App\Enums\Sessions;

/**
 * Which sessions of a run a cancel or a move reaches (docs/design.md EVT-15), the usual calendars' three
 * choices. A session that has started, is canceled or holds attendance is left as it is, whichever is chosen.
 */
enum SessionRange: string
{
    /** The session named alone, as for a session of no run. */
    case ThisSession = 'thisSession';

    /** The session named and every session of its run that starts after it. */
    case ThisAndFollowing = 'thisAndFollowing';

    /** Every session of the run that has not started. */
    case AllSessions = 'allSessions';
}
