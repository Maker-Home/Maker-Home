<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Memberships;

use App\Http\Requests\Memberships\ChangePlanRequest;
use App\Http\Resources\Memberships\Plan;
use App\Models\Memberships\Plan as PlanRecord;
use App\Services\Memberships\PlanResources;
use App\Services\Memberships\PlanService;
use App\Support\Refusal;

/**
 * Change a plan, its price included (MEM-3, ACC-16, PRM-2): only the fields sent
 * change. The areas it grants and its hours are two of them, each sent whole, written in the same
 * transaction as the rest and each kept in the audit trail as a line of its own; one refusal changes
 * nothing. Only what is sent is judged, so the areas or the hours sent alone are never refused for a fact
 * stored before.
 */
final readonly class ChangePlan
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
     * Change it.
     *
     * @param  ChangePlanRequest  $request  What changes.
     * @param  PlanRecord  $planId  The plan the path named.
     * @return Plan|Refusal A refusal: `currencyRefused` naming `price` for a price in another currency than the
     *                      organization's; `invalidArgument` naming `price` for a price below nothing, the period's
     *                      field at fault under `hours`, or `areaIds` for more than twenty-five areas or one
     *                      given twice; `unknownReference` naming `areaIds.<its place>` for an id that is no
     *                      area, or a retired area the plan does not grant already; or `stillDependedOn`
     *                      naming `peopleCovered` for fewer people than a household a membership on the plan
     *                      covers; `unknownReference` naming `firstTermStartsAfterProgramId` for an id that is no
     *                      program, or a retired program the plan does not name already, or `programGrantsNothing` for
     *                      a program that grants no certification (MEM-24).
     */
    public function __invoke(ChangePlanRequest $request, PlanRecord $planId): Plan|Refusal
    {
        $change = $request->change();
        if ($change instanceof Refusal) {
            return $change;
        }
        $plan = $this->plans->change($planId, $change);

        return $plan instanceof Refusal ? $plan : $this->resources->one($plan);
    }
}
