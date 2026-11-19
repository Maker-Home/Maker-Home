<?php

declare(strict_types=1);

namespace App\Enums\NoShows;

/**
 * Where a block from registering stands (docs/design.md EVT-21): waiting for an admin, or how it was
 * decided.
 */
enum RegistrationBlockState: string
{
    /** The ladder calls for it, and it waits for an admin to approve it or let it go. */
    case Pending = 'pending';

    /** An admin approved it, and it runs for its days from its start. */
    case Approved = 'approved';

    /** An admin let it go, with a reason. */
    case Declined = 'declined';

    /** The system withdrew it while it waited, since the no-show that called for it no longer does. */
    case Withdrawn = 'withdrawn';
}
