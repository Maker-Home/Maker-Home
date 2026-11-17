<?php

declare(strict_types=1);

namespace App\Enums\ClassRequests;

/**
 * Where a class request stands (docs/design.md EVT-17): open, or how it ended. Worked out from how it
 * ended, never stored apart.
 */
enum ClassRequestStatus: string
{
    /** It waits for a class of its course, or for an admin to consider the suggestion. */
    case Open = 'open';

    /** A class of its course was published, and its person was told. */
    case Scheduled = 'scheduled';

    /** Its person withdrew it. */
    case Withdrawn = 'withdrawn';

    /** An admin closed it, with a reason its person was told. */
    case Closed = 'closed';

    /**
     * The status of a request that ended as given, or of one open.
     *
     * @param  ?ClassRequestEnd  $end  How it ended; null while it is open.
     */
    public static function of(?ClassRequestEnd $end): self
    {
        return $end === null ? self::Open : self::from($end->value);
    }
}
