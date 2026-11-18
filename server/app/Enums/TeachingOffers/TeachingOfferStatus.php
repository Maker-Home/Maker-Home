<?php

declare(strict_types=1);

namespace App\Enums\TeachingOffers;

/**
 * Where an offer to teach stands (docs/design.md EVT-18): open, or how it ended. Worked out from how it
 * ended, never stored apart.
 */
enum TeachingOfferStatus: string
{
    /** It waits for an admin who manages events to accept or decline it. */
    case Open = 'open';

    /** It was accepted. */
    case Accepted = 'accepted';

    /** It was declined. */
    case Declined = 'declined';

    /** Its instructor withdrew it. */
    case Withdrawn = 'withdrawn';

    /**
     * The status of an offer that ended as given, or of one open.
     *
     * @param  ?TeachingOfferEnd  $end  How it ended; null while it is open.
     */
    public static function of(?TeachingOfferEnd $end): self
    {
        return $end === null ? self::Open : self::from($end->value);
    }
}
