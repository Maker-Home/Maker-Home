<?php

declare(strict_types=1);

namespace App\Enums\Services;

/**
 * How an entry on the waitlist of an extra service ended (docs/design.md SVC-10), kept once when it ends.
 */
enum ServiceWaitlistEntryEnd: string
{
    /** Its person took the service. */
    case Accepted = 'accepted';

    /** Its person left the waitlist, or an admin removed the entry. */
    case Left = 'left';
}
