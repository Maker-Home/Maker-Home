<?php

declare(strict_types=1);

namespace App\Enums\Services;

/**
 * Where an entry on the waitlist of an extra service stands (docs/design.md SVC-10), worked out when asked
 * and never stored, by the first that fits.
 */
enum ServiceWaitlistEntryState: string
{
    /** It ended as its person took the service, with the unit offered or one free. */
    case Accepted = 'accepted';

    /** It ended as its person left the waitlist, or an admin removed it; leaving with an offer declines the unit. */
    case Left = 'left';

    /** The service is no longer offered, so the entry waits for nothing. */
    case Closed = 'closed';

    /** A unit is held for it until its offer runs out. */
    case Offered = 'offered';

    /** It waits for a unit. */
    case Waiting = 'waiting';
}
