<?php

declare(strict_types=1);

namespace App\Contracts\Memberships;

use App\Models\Memberships\Membership;
use App\Models\Memberships\Plan;

/**
 * The plan a membership's term is billed at (docs/design.md MEM-7, PAY-33): the plan on record, unless a
 * change of plan waits for the day the term begins. The billing schedule asks it for each term it prices.
 * It reads and writes nothing.
 *
 * Until the membership changes part binds its own, the default answers the plan on record.
 */
interface TermPlans
{
    /**
     * The plan the term beginning on a day is billed at.
     *
     * @param  Membership  $membership  The membership.
     * @param  string  $termStartsOn  The term's first day, `Y-m-d` in the organization's time zone.
     */
    public function planFor(Membership $membership, string $termStartsOn): Plan;
}
