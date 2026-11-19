<?php

declare(strict_types=1);

namespace App\Enums\InstructorApplications;

/**
 * Where an instructor application stands (docs/design.md EVT-41): open, or how it ended. Worked out from
 * how it ended, never stored apart.
 */
enum InstructorApplicationStatus: string
{
    /** It waits for an admin who manages events to accept or decline it. */
    case Open = 'open';

    /** It was accepted. */
    case Accepted = 'accepted';

    /** It was declined. */
    case Declined = 'declined';

    /** The person withdrew it. */
    case Withdrawn = 'withdrawn';

    /**
     * The status of an application that ended as given, or of one open.
     *
     * @param  ?InstructorApplicationEnd  $end  How it ended; null while it is open.
     */
    public static function of(?InstructorApplicationEnd $end): self
    {
        return $end === null ? self::Open : self::from($end->value);
    }
}
