<?php

declare(strict_types=1);

namespace App\Enums\Certifications;

/**
 * Where a person's holding of a certification stands on a day (docs/design.md CERT-6, CERT-7, CERT-9),
 * worked out from its last grant's period and the certification's figures, and never stored (P6).
 */
enum CertificationState: string
{
    /** Inside its validity period, before renewal opens; or with no validity period, which is always current. It counts. */
    case Current = 'current';

    /** Still current, and inside the window before it runs out in which it may be renewed. It counts, with a reminder. */
    case DueForRenewal = 'dueForRenewal';

    /** Past its validity period, but still within the time after it in which it can be renewed. It does not count. */
    case Expired = 'expired';

    /** Expired for longer than it can be renewed. It does not count, and is earned again from the start. */
    case Lapsed = 'lapsed';

    /** Revoked by an admin, with a reason. It does not count, and a later grant starts a new holding. */
    case Revoked = 'revoked';

    /**
     * Whether a holding in this state counts at a tool, or for a course that requires it (CERT-6).
     */
    public function counts(): bool
    {
        return $this === self::Current || $this === self::DueForRenewal;
    }

    /**
     * Whether the holder of a holding in this state still reads what the certification gives its holders
     * to read (CNT-7): held, and not yet to be earned again, so current, due for renewal or expired
     * (CERT-6, CERT-7); never lapsed or revoked.
     */
    public function renewable(): bool
    {
        return $this->counts() || $this === self::Expired;
    }
}
