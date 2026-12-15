<?php

declare(strict_types=1);

namespace App\Enums\SessionListings;

/**
 * Where a listing of a session stands at its place (docs/design.md EVT-13, EVT-38, P6), worked out each
 * time and never kept.
 */
enum SessionListingStatus: string
{
    /** Nothing was posted there and nothing is due: the place is switched off for the session, or the session was canceled before it was posted. */
    case NotPosted = 'notPosted';

    /** Something is due and is being sent. */
    case Pending = 'pending';

    /** The place says what the session now says. */
    case Posted = 'posted';

    /** Something is due, and the place takes it only by hand: it waits for a person to post it and mark it posted. */
    case Waiting = 'waiting';

    /** Something is due, and the last try failed; it is tried again. */
    case Failed = 'failed';

    /** The listing was canceled at the place. */
    case Canceled = 'canceled';
}
