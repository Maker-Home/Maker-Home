<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Memberships;

use App\Http\Requests\Memberships\ChangePlanRequest;
use App\Http\Resources\Memberships\Plan;
use App\Models\Memberships\Plan as PlanRecord;
use App\Services\Memberships\PlanAnswers;
use App\Services\Memberships\PlanService;
use App\Support\Refusal;

/**
 * Change a plan, its price included (docs/design.md MEM-3, PRM-2, D175): only the fields sent change.
 */
final readonly class ChangePlan
{
    /**
     * @param  PlanService  $plans  The plans.
     * @param  PlanAnswers  $answers  The plan's answer.
     */
    public function __construct(
        private PlanService $plans,
        private PlanAnswers $answers,
    ) {}

    /**
     * Change it.
     *
     * @param  ChangePlanRequest  $request  What changes.
     * @param  PlanRecord  $planId  The plan the path named.
     * @return Plan|Refusal A refusal: `malformed` naming `price` for a price below nothing, or
     *                      `stillDependedOn` naming `peopleCovered` for fewer people than a household a
     *                      membership on the plan covers.
     */
    public function __invoke(ChangePlanRequest $request, PlanRecord $planId): Plan|Refusal
    {
        $plan = $this->plans->change($planId, $request->change());

        return $plan instanceof Refusal ? $plan : $this->answers->one($plan);
    }
}
