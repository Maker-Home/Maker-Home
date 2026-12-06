<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Where a person stands with one certification: the states the server works out for a holding from its
 * dates and its revocation, with the API's values. Each is drawn as the kit's status (<x-status>) with its
 * word, so the colour is never the only sign.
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

    /**
     * The word its status shows.
     */
    public function word(): string
    {
        return match ($this) {
            self::Current => 'Current',
            self::DueForRenewal => 'Due for renewal',
            self::Expired => 'Expired',
            self::Lapsed => 'Lapsed',
            self::Revoked => 'Revoked',
        };
    }

    /**
     * The tone of its status: success while it counts, warning while it counts and renewal is open,
     * danger where it stopped counting and can be put right or was withdrawn, and neutral where it must
     * be earned from the start.
     */
    public function tone(): Tone
    {
        return match ($this) {
            self::Current => Tone::Success,
            self::DueForRenewal => Tone::Warning,
            self::Expired, self::Revoked => Tone::Danger,
            self::Lapsed => Tone::Neutral,
        };
    }
}
