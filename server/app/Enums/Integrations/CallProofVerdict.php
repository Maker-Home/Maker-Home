<?php

declare(strict_types=1);

namespace App\Enums\Integrations;

/**
 * What a provider found when asked to prove an incoming call (docs/design.md SEC-26, PAY-54).
 */
enum CallProofVerdict: string
{
    /** The call is genuine. */
    case Proven = 'proven';

    /** It can be proven only by asking its sender back, which the job does as its first step. */
    case AskBack = 'askBack';

    /** It is not genuine. */
    case Refused = 'refused';
}
