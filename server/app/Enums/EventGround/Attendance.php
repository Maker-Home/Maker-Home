<?php

declare(strict_types=1);

namespace App\Enums\EventGround;

/**
 * Whether a person came to a class they registered for (docs/design.md EVT-9, EVT-21, P6), worked out from
 * the check-ins and the moments and never stored. Neither is said while nothing is known.
 */
enum Attendance: string
{
    /** Checked in at a meeting of the class. */
    case Attended = 'attended';

    /**
     * Checked in at no meeting, once attendance is submitted, and not canceled before the cancellation
     * deadline.
     */
    case NoShow = 'noShow';
}
