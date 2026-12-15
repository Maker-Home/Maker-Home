<?php

declare(strict_types=1);

namespace App\Enums\CheckoutGuard;

/**
 * Which of the checkout guard's numbers a count has reached in the window (docs/design.md SEC-12).
 */
enum CheckoutGuardThreshold: string
{
    /**
     * The number of declines or of starts for one source: its own checkouts are refused until the window
     * passes, and nobody else's. A payment method and a session are only listed at it.
     */
    case OwnNumber = 'ownNumber';

    /** The declines of every public form together reached the pause's number. */
    case PauseNumber = 'pauseNumber';
}
