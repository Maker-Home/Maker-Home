<?php

declare(strict_types=1);

namespace App\Enums\Events;

/**
 * Which events of a run a cancel or a move reaches (docs/design.md EVT-15), the usual calendars' three
 * choices. An event that has started, is canceled or holds attendance is left as it is, whichever is chosen.
 */
enum EventRange: string
{
    /** The event named alone, as for an event of no run. */
    case ThisEvent = 'thisEvent';

    /** The event named and every event of its run that starts after it. */
    case ThisAndFollowing = 'thisAndFollowing';

    /** Every event of the run that has not started. */
    case AllEvents = 'allEvents';
}
