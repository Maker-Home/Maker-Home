<?php

declare(strict_types=1);

namespace App\Contracts\Billing;

use App\Models\Memberships\Membership;
use App\Support\Seams\RenewalHolds;

/**
 * A reason the billing schedule does not renew a membership by itself on a day (docs/design.md PAY-33,
 * PAY-59): a legacy subscription that a payment company still runs for it, a change that waits. A part
 * that has such a reason registers one in {@see RenewalHolds}; the schedule asks every
 * one, and the membership's own source leaves it out while any holds. It reads and writes nothing.
 */
interface RenewalHold
{
    /**
     * Why the membership is not renewed by itself on the day, if it is held.
     *
     * @param  Membership  $membership  The membership.
     * @param  string  $onDay  The day, `Y-m-d` in the organization's time zone.
     * @return ?string The reason, in words for an admin; null where this hold does not apply.
     */
    public function reason(Membership $membership, string $onDay): ?string;
}
