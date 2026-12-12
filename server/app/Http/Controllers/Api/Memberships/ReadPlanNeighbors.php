<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Memberships;

use App\Http\Resources\Lists\ListNeighbor;
use App\Http\Resources\Lists\ListNeighbors;
use App\Models\Memberships\Plan;
use App\Services\Memberships\PlanListVisibility;
use App\Services\Memberships\PlanService;
use App\Support\Api\Caller;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Read where a plan stands in the list of plans (docs/design.md ADM-1, MEM-3): the plans before and after it
 * in the list's own order, the oldest first, as listing the plans gives them to the caller, its place and
 * the total, so that a plan's page can step through the list. Each neighbor is named by its name, as the
 * list's row gives it. The list takes no filter, so the read takes no field. The list is worked out afresh
 * and nothing is kept.
 *
 * Anyone may call it, as anyone may list the plans. The plan the path names is refused as reading it is,
 * before anything of the list is read, and counted the same ({@see PlanListVisibility::refusalToRead()}). The list
 * is the one the caller is given ({@see PlanListVisibility::everyPlan()}): to a caller who does not hold
 * `members.plan.view`, only the plans joined online, so a plan they are not given is never a neighbor and
 * never counted.
 */
final readonly class ReadPlanNeighbors
{
    /**
     * @param  PlanService  $plans  The list.
     * @param  PlanListVisibility  $visibility  Which plans the caller is given.
     */
    public function __construct(
        private PlanService $plans,
        private PlanListVisibility $visibility,
    ) {}

    /**
     * The plan's place.
     *
     * @param  Request  $request  The call.
     * @param  Plan  $planId  The plan the path named.
     * @return ListNeighbors|Refusal A refusal with code `permissionMissing` naming `members.plan.view` for a plan
     *                               not joined online, to a caller who is not given every plan.
     */
    public function __invoke(Request $request, Plan $planId): ListNeighbors|Refusal
    {
        $refused = $this->visibility->refusalToRead($request, $planId);
        if ($refused !== null) {
            return $refused;
        }
        $neighbors = $this->plans->neighbors($planId, ! $this->visibility->everyPlan(Caller::of($request)));

        return ListNeighbors::of($neighbors->map(static fn (Plan $plan): ListNeighbor => new ListNeighbor($plan->publicId(), $plan->name)));
    }
}
