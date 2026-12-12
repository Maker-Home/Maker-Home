<?php

declare(strict_types=1);

namespace App\Support\Access;

use App\Enums\Memberships\MembershipStatus;
use App\Models\Memberships\Plan;
use App\Services\Access\AccessDecision;
use App\Support\Hours\WeeklyHours;

/**
 * What one membership that covers a person at a moment grants them there (docs/design.md MEM-3, ACC-16,
 * ACC-2 step 4): its status for the person then, good or grace; its plan on the organization's day of the
 * moment; the areas the plan grants and the areas above them, the way in to them; and the plan's hours. It
 * works out nothing: whether it lets the person in somewhere is {@see AccessDecision}'s alone.
 */
final readonly class PlanGrant
{
    /**
     * @param  MembershipStatus  $status  The membership's status for the person at the moment: good or grace.
     * @param  Plan  $plan  The membership's plan on the organization's day of the moment.
     * @param  list<int>  $areaKeys  The row keys of the areas the plan grants, retired ones among them; empty
     *                               where it grants every area.
     * @param  list<int>  $aboveKeys  The row keys of every area above an area the plan grants that is not
     *                                retired, which a person passes through to reach it; empty where it
     *                                grants every area.
     * @param  WeeklyHours  $hours  The plan's hours; none for every hour.
     *
     * @throws \InvalidArgumentException For a status that lets nobody in by a plan.
     */
    public function __construct(
        public MembershipStatus $status,
        public Plan $plan,
        public array $areaKeys,
        public array $aboveKeys,
        public WeeklyHours $hours,
    ) {
        if ($status !== MembershipStatus::Good && $status !== MembershipStatus::Grace) {
            throw new \InvalidArgumentException('A plan grants a person something only through a membership in good standing or grace.');
        }
        if ($areaKeys === [] && $aboveKeys !== []) {
            throw new \InvalidArgumentException('A plan that grants every area names no area above one.');
        }
    }
}
