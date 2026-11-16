<?php

declare(strict_types=1);

namespace App\Enums\CheckoutGuard;

/**
 * What a claim of the checkout guard is for (docs/design.md SEC-12): each is inserted once, and only the
 * call that newly took it acts.
 */
enum CheckoutGuardClaimType: string
{
    /** A checkout's outcome was counted, under the public id that names the attempt once. */
    case Outcome = 'outcome';

    /** The alert that every public checkout asks a challenge was posted, for one window. */
    case ChallengeAlert = 'challengeAlert';

    /** One source reached its own number and was logged, for one window. */
    case SourceHeld = 'sourceHeld';
}
