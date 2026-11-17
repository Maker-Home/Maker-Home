<?php

declare(strict_types=1);

namespace App\Enums\ClassRequests;

/**
 * How a class request ended (docs/design.md EVT-17), kept once when it ends.
 */
enum ClassRequestEnd: string
{
    /** A class of its course was published, and its person was told. */
    case Scheduled = 'scheduled';

    /** Its person withdrew it. */
    case Withdrawn = 'withdrawn';

    /** An admin closed it, with a reason its person was told. */
    case Closed = 'closed';
}
