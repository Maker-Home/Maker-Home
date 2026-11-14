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

    /** Declines from one source reached the second number, and the guard paused it by itself (SEC-12). */
    case Declines = 'declines';
}
