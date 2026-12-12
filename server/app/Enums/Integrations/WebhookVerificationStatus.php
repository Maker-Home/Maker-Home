<?php

declare(strict_types=1);

namespace App\Enums\Integrations;

/**
 * What a plugin found when asked to verify an incoming webhook (docs/design.md SEC-26, PAY-54).
 */
enum WebhookVerificationStatus: string
{
    /** The webhook is genuine. */
    case Verified = 'verified';

    /** It can be verified only by asking its sender, which the job does as its first step. */
    case VerifyWithSender = 'verifyWithSender';

    /** It is not genuine. */
    case Refused = 'refused';
}
