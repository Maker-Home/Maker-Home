<?php

declare(strict_types=1);

namespace App\Services\Stubs;

use App\Contracts\Memberships\TermPlans;
use App\Contracts\Stubs\StubBinding;
use App\Models\Memberships\Membership;
use App\Models\Memberships\Plan;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * The plan of a term until the membership changes part binds its own (docs/design.md MEM-7): every term is
 * billed at the plan on record, since no change of plan can wait for a day yet. It is a service and not a
 * value of the stubs' support, because it reads the plan's record.
 */
final readonly class PlanOnRecordTermPlans implements StubBinding, TermPlans
{
    /**
     * The plan on record.
     *
     * @param  Membership  $membership  The membership.
     * @param  string  $termStartsOn  The term's first day, unread.
     */
    #[\Override]
    public function getPlan(Membership $membership, string $termStartsOn): Plan
    {
        return Plan::query()->whereKey($membership->plan_id)->firstOrFail();
    }

    /**
     * The plan on record of each of some memberships, in one statement.
     *
     * @param  list<Membership>  $memberships  The memberships.
     * @return \Closure(Membership, string): Plan Given one of the memberships and a term's first day, unread.
     */
    #[\Override]
    public function getPlanResolver(array $memberships): \Closure
    {
        $plans = $memberships === [] ? [] : Plan::query()->whereIn('id', array_values(array_unique(array_map(static fn (Membership $membership): int => $membership->plan_id, $memberships))))->get()->keyBy('id')->all();

        return static fn (Membership $membership, string $termStartsOn): Plan => $plans[$membership->plan_id] ?? throw (new ModelNotFoundException)->setModel(Plan::class, [$membership->plan_id]);
    }
}
