<?php

declare(strict_types=1);

namespace App\Enums\Registrations;

/**
 * Where a place on a session's waitlist stands (docs/design.md EVT-31), worked out when asked and never
 * stored, by the first that fits.
 */
enum WaitlistEntryState: string
{
    /** It ended as the seat offered was taken: by a purchase opened for it, or by registering. */
    case Accepted = 'accepted';

    /** It ended as the person left the list, or an admin removed it; leaving with an offer declines the seat. */
    case Left = 'left';

    /** The session no longer takes registrations, so the place waits for nothing. */
    case Closed = 'closed';

    /** A seat is held for it until its offer runs out. */
    case Offered = 'offered';

    /** It waits for a seat. */
    case Waiting = 'waiting';
}
