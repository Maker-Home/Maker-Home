<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Memberships;

use App\Http\Requests\Memberships\ChangePlanRequest;
use App\Http\Resources\Memberships\Plan;
use App\Models\Memberships\Plan as PlanRecord;
use App\Services\Memberships\PlanService;

/**
 * Change a plan, its price included (docs/design.md MEM-3, PRM-2, D175): only the fields sent change.
 */
final readonly class ChangePlan
{
    /**
     * @param  PlanService  $plans  The plans.
     */
    public function __construct(private PlanService $plans) {}

    /**
     * Change it.
     *
     * @param  ChangePlanRequest  $request  What changes.
     * @param  PlanRecord  $planId  The plan the path named.
     */
    public function __invoke(ChangePlanRequest $request, PlanRecord $planId): Plan
    {
        return Plan::of($this->plans->change($planId, $request->change()));
    }
}
