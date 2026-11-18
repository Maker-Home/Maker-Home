<?php

declare(strict_types=1);

namespace App\Enums\Registrations;

/**
 * Where an event walk-in code stands (docs/design.md EVT-40), worked out each time and never stored.
 */
enum EventWalkInCodeStatus: string
{
    /** Nobody has taken its seat yet, and it still lets a person register with it. */
    case Open = 'open';

    /** A person has taken its seat and is paying for it, and is not on the roster yet. */
    case Paying = 'paying';

    /** A person registered with it, and is on the roster. */
    case Used = 'used';

    /** It lets nobody in any more: it ran out, a newer code of its maker's for the event ended it, its maker no longer teaches the event, or attendance is submitted. */
    case Ended = 'ended';
}
