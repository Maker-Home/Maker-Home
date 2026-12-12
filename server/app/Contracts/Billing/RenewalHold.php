<?php

declare(strict_types=1);

namespace App\Contracts\Billing;

use App\Models\Memberships\Membership;
use App\Support\Stubs\RenewalHolds;

/**
 * A reason the billing schedule does not renew a membership by itself on a day (docs/design.md PAY-33,
 * PAY-59): a legacy subscription that a payment company still runs for it, a change that waits. A part
 * that has such a reason registers one in {@see RenewalHolds}; the schedule asks every
 * one, for every membership it asks about at once, and the membership's own source leaves it out while
 * any holds. It reads and writes nothing.
 */
interface RenewalHold
{
    /**
     * Why each membership asked about is not renewed by itself on the day it is asked about, if it is held:
     * read for every one asked at once, in a number of statements that does not grow with how many.
     *
     * @param  list<array{membership: Membership, onDay: string}>  $asked  Each membership and its day, `Y-m-d` in the organization's time zone.
     * @return array<int, string> The reason, in words for an admin, by the position of what was asked; one this hold does not apply to is left out.
     */
    public function getReasons(array $asked): array;
}
