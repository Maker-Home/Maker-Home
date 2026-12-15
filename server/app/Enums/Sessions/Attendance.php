<?php

declare(strict_types=1);

namespace App\Enums\Sessions;

/**
 * Whether a person came to a session they registered for (docs/design.md EVT-9, EVT-21, P6), worked out from
 * the check-ins and the moments and never stored. Neither is said while nothing is known.
 */
enum Attendance: string
{
    /** Checked in at the session. */
    case Attended = 'attended';

    /**
     * Not checked in, once attendance is submitted, and not canceled before the cancellation
     * deadline.
     */
    case NoShow = 'noShow';
}
