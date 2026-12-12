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
    public function getPlan(Membership $membership, string $termStartsOn): Plan;

    /**
     * The plans the terms of some memberships are billed at, read for them all at once: what answers, for
     * any of them and any term's first day, the plan {@see getPlan()} answers, reading nothing more.
     *
     * @param  list<Membership>  $memberships  The memberships.
     * @return \Closure(Membership, string): Plan Given one of the memberships and a term's first day, `Y-m-d`.
     */
    public function getPlanResolver(array $memberships): \Closure;
}
