<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Where a person stands with one certification, as its card shows it (<x-certification>). The first five
 * are the states the server works out for a holding from its dates and its revocation, with the API's
 * values; the last is the card's own, for a certification the person holds no holding of, as a tool's
 * list of what it requires shows one. Each is drawn with its word beside a coloured dot, so the colour
 * is never the only sign.
 */
enum CertificationState: string
{
    /** Inside its validity period, or with none. */
    case Current = 'current';

    /** Still current, and inside the time before it runs out when renewal is open. */
    case DueForRenewal = 'dueForRenewal';

    /** Past its validity period, and still within the time it can be renewed. */
    case Expired = 'expired';

    /** Expired for longer than it can be renewed: it is earned again from the start. */
    case Lapsed = 'lapsed';

    /** Withdrawn by an admin, with a reason. */
    case Revoked = 'revoked';

    /** Never held: the person has no holding of it. */
    case NotHeld = 'notHeld';

    /**
     * The word the card shows beside its dot.
     */
    public function word(): string
    {
        return match ($this) {
            self::Current => 'Current',
            self::DueForRenewal => 'Due for renewal',
            self::Expired => 'Expired',
            self::Lapsed => 'Lapsed',
            self::Revoked => 'Revoked',
            self::NotHeld => 'Not held',
        };
    }

    /**
     * The class of the word and its dot: green while it counts, amber while it counts and renewal is
     * open, red where it stopped counting and can be put right or was withdrawn, and grey where it must
     * be earned from the start.
     */
    public function classes(): string
    {
        return match ($this) {
            self::Current => 'mh-cert__state',
            self::DueForRenewal => 'mh-cert__state mh-cert__state--due',
            self::Expired, self::Revoked => 'mh-cert__state mh-cert__state--stopped',
            self::Lapsed, self::NotHeld => 'mh-cert__state mh-cert__state--none',
        };
    }
}
