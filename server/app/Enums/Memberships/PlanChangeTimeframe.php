<?php

declare(strict_types=1);

namespace App\Enums\Memberships;

/**
 * When a change of a membership's plan takes effect (docs/design.md PAY-40, PAY-41, PAY-44).
 */
enum PlanChangeTimeframe: string
{
    /** At once: a dearer plan of the same term length, with the difference charged now. */
    case Now = 'now';

    /** On the next billing day: any other change, with nothing charged now and the renewal at the new price. */
    case Renewal = 'renewal';
}
