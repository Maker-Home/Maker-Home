<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Memberships;

use App\Http\Requests\Memberships\CreatePlanRequest;
use App\Http\Resources\Memberships\Plan;
use App\Services\Memberships\PlanAnswers;
use App\Services\Memberships\PlanService;
use App\Support\Refusal;

/**
 * Make a plan (docs/design.md MEM-3, PRM-2, D175): its price, its term, how many people it covers, its
 * grace period, whether a membership on it needs an admin's approval before it starts, and whether the
 * public can buy it. Of the starting roles, the treasurer's and the system admin's hold the permission.
 */
final readonly class CreatePlan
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
     * Make it.
     *
     * @param  CreatePlanRequest  $request  The plan's facts.
     * @return Plan|Refusal A refusal with code `malformed` naming `price` for a price below nothing.
     */
    public function __invoke(CreatePlanRequest $request): Plan|Refusal
    {
        $plan = $this->plans->create($request->plan());

        return $plan instanceof Refusal ? $plan : $this->answers->one($plan);
    }
}
