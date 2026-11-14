<?php

declare(strict_types=1);

namespace App\Services\Seams;

use App\Contracts\Memberships\TermPlans;
use App\Contracts\Seams\SeamDefault;
use App\Models\Memberships\Membership;
use App\Models\Memberships\Plan;

/**
 * The plan of a term until the membership changes part binds its own (docs/design.md MEM-7): every term is
 * billed at the plan on record, since no change of plan can wait for a day yet. It is a service and not a
 * value of the seams' support, because it reads the plan's record.
 */
final readonly class PlanOnRecordTermPlans implements SeamDefault, TermPlans
{
    /**
     * The plan on record.
     *
     * @param  Membership  $membership  The membership.
     * @param  string  $termStartsOn  The term's first day, unread.
     */
    #[\Override]
    public function planFor(Membership $membership, string $termStartsOn): Plan
    {
        return Plan::query()->whereKey($membership->plan_id)->firstOrFail();
    }
}
