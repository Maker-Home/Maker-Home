<?php

declare(strict_types=1);

namespace App\Enums\SessionChangeRequests;

/**
 * Where a request to move or cancel a session stands (docs/design.md EVT-11): waiting for an admin, or how
 * it was decided.
 */
enum SessionChangeRequestState: string
{
    /** It waits in the events role's list for an admin to approve or decline it. */
    case Pending = 'pending';

    /** An admin approved it, and the move or the cancel was made. */
    case Approved = 'approved';

    /** An admin declined it, with words the instructor was told. */
    case Declined = 'declined';

    /** The instructor withdrew it, or the session was moved or canceled while it waited. */
    case Withdrawn = 'withdrawn';
}
