<?php

declare(strict_types=1);

namespace App\Enums\Registrations;

/**
 * How a place on a session's waitlist ended (docs/design.md EVT-31), kept once when it ends.
 */
enum WaitlistEntryEnd: string
{
    /** The seat offered was taken. */
    case Accepted = 'accepted';

    /** The person left the list, or an admin removed the place. */
    case Left = 'left';
}
