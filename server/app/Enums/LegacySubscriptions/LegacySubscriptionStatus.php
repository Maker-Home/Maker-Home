<?php

declare(strict_types=1);

namespace App\Enums\LegacySubscriptions;

/**
 * Where a legacy subscription stands, worked out from its record and never stored (docs/design.md PAY-56,
 * PAY-59, P6).
 */
enum LegacySubscriptionStatus: string
{
    /** The payment company still runs it, and it holds its membership's renewal here. */
    case Active = 'active';

    /** The member moved to a saved method here. */
    case Moved = 'moved';

    /** It ended at the payment company. */
    case Ended = 'ended';
}
