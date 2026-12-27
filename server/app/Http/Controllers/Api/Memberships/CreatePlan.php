<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Memberships;

use App\Http\Requests\Memberships\CreatePlanRequest;
use App\Http\Resources\Memberships\Plan;
use App\Services\Memberships\PlanResources;
use App\Services\Memberships\PlanService;
use App\Support\Refusal;

/**
 * Make a plan (MEM-3, PRM-2): its price, its term, how many people it covers, its
 * grace period, whether a membership on it needs an admin's approval before it starts, whether the
 * public can buy it, and the areas it grants and its hours (ACC-16). Of the starting roles, the
 * treasurer's and the system admin's hold the permission.
 */
final readonly class CreatePlan
{
    /**
     * @param  PlanService  $plans  The plans.
     * @param  PlanResources  $resources  The plan's answer.
     */
    public function __construct(
        private PlanService $plans,
        private PlanResources $resources,
    ) {}

    /**
     * Make it.
     *
     * @param  CreatePlanRequest  $request  The plan's facts.
     * @return Plan|Refusal A refusal with code `currencyRefused` naming `price` for a price in another currency
     *                      than the organization's; or `invalidArgument` naming `price` for a price below nothing, the
     *                      period's field at fault under `hours`, or `areaIds` for more than twenty-five areas
     *                      or one given twice; or `unknownReference` naming `areaIds.<its place>` for an id
     *                      that is no area or a retired one, or naming `firstTermStartsAfterProgramId` for an id
     *                      that is no program or a retired one; or `programGrantsNothing` for a program that grants no
     *                      certification (MEM-24). No plan is made.
     */
    public function __invoke(CreatePlanRequest $request): Plan|Refusal
    {
        $made = $request->plan();
        if ($made instanceof Refusal) {
            return $made;
        }
        $plan = $this->plans->create($made);

        return $plan instanceof Refusal ? $plan : $this->resources->one($plan);
    }
}
