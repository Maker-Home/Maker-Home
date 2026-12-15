<?php

declare(strict_types=1);

namespace App\Enums\TeachingOffers;

/**
 * How an offer to teach ended (docs/design.md EVT-18), kept once when it ends.
 */
enum TeachingOfferEnd: string
{
    /** An admin who manages events accepted it: the instructor was put on the session, or a session was made. */
    case Accepted = 'accepted';

    /** An admin declined it, with a reason the instructor was told. */
    case Declined = 'declined';

    /** Its instructor withdrew it. */
    case Withdrawn = 'withdrawn';
}
