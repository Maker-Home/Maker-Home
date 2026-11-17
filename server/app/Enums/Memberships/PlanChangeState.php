<?php

declare(strict_types=1);

namespace App\Enums\Memberships;

/**
 * Where a change of a membership's plan stands (docs/design.md MEM-7, PAY-40, PAY-41).
 */
enum PlanChangeState: string
{
    /** Made at once, and waiting for its charge: the plan changes when the charge succeeds. */
    case Pending = 'pending';

    /** A move down an admin made for the end of the paid term, waiting for the day after the paid-through day, when it takes effect; an admin can remove it until then. */
    case Scheduled = 'scheduled';

    /** In effect: the membership is on the new plan from the day it took effect. */
    case Applied = 'applied';

    /** Its charge failed or was dropped, so the plan did not change, and its invoice was voided whole. */
    case Failed = 'failed';

    /** Removed before it took effect, by the payer or an admin, or by canceling or ending the membership. */
    case Removed = 'removed';

    /**
     * Whether it waits to take effect: pending or scheduled.
     */
    public function isWaiting(): bool
    {
        return $this === self::Pending || $this === self::Scheduled;
    }
}
