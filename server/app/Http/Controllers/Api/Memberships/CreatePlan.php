<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Memberships;

use App\Http\Requests\Memberships\CreatePlanRequest;
use App\Http\Resources\Memberships\Plan;
use App\Services\Memberships\PlanService;

/**
 * Make a plan (docs/design.md MEM-3, PRM-2, D175). Who may is the permission function's answer to the
 * permission the route declares, which only the treasurer's role holds.
 */
final readonly class CreatePlan
{
    /**
     * @param  PlanService  $plans  The plans.
     */
    public function __construct(private PlanService $plans) {}

    /**
     * Make it.
     *
     * @param  CreatePlanRequest  $request  The plan's facts.
     */
    public function __invoke(CreatePlanRequest $request): Plan
    {
        return Plan::of($this->plans->create($request->plan()));
    }
}
