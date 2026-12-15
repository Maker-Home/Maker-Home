<?php

declare(strict_types=1);

namespace App\Enums\SessionRequests;

/**
 * Where a session request stands (docs/design.md EVT-17): open, or how it ended. Worked out from how it
 * ended, never stored apart.
 */
enum SessionRequestStatus: string
{
    /** It waits for a session of its program, or for an admin to consider the suggestion. */
    case Open = 'open';

    /** A session of its program was published, and its person was told. */
    case Scheduled = 'scheduled';

    /** Its person withdrew it. */
    case Withdrawn = 'withdrawn';

    /** An admin closed it, with a reason its person was told. */
    case Closed = 'closed';

    /**
     * The status of a request that ended as given, or of one open.
     *
     * @param  ?SessionRequestEnd  $end  How it ended; null while it is open.
     */
    public static function of(?SessionRequestEnd $end): self
    {
        return $end === null ? self::Open : self::from($end->value);
    }
}
