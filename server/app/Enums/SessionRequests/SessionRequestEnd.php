<?php

declare(strict_types=1);

namespace App\Enums\SessionRequests;

/**
 * How a session request ended (docs/design.md EVT-17), kept once when it ends.
 */
enum SessionRequestEnd: string
{
    /** A session of its program was published, and its person was told. */
    case Scheduled = 'scheduled';

    /** Its person withdrew it. */
    case Withdrawn = 'withdrawn';

    /** An admin closed it, with a reason its person was told. */
    case Closed = 'closed';
}
