<?php

declare(strict_types=1);

namespace App\Enums\CheckoutGuard;

/**
 * What paused public checkout (docs/design.md SEC-12, SEC-29). Who did is the audit trail's.
 */
enum CheckoutGuardPauseCause: string
{
    /** An admin paused it, in one step (SEC-29). */
    case ByHand = 'byHand';

    /**
     * The declines of every public form together reached the pause's number since checkout was last
     * resumed, and the guard paused it by itself (SEC-12).
     */
    case Declines = 'declines';

    /**
     * The declines of every public form together reached the number at which a challenge is asked, and no
     * challenge plugin could be had to show one, so the guard closed public checkout by itself rather than
     * leave it open unasked (SEC-12, SEC-15).
     */
    case NoChallenge = 'noChallenge';

    /**
     * Whether the guard made the pause by itself, from its counts, rather than an admin.
     */
    public function byTheGuard(): bool
    {
        return $this !== self::ByHand;
    }
}
