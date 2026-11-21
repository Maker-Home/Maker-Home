<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Memberships;

use App\Http\Requests\Memberships\SetPlanAreasRequest;
use App\Http\Resources\Memberships\Plan;
use App\Models\Memberships\Plan as PlanRecord;
use App\Services\Memberships\PlanAccessLimits;
use App\Services\Memberships\PlanAnswers;
use App\Support\Refusal;

/**
 * Set the areas a plan grants (docs/design.md MEM-3, PRM-2), sent whole: a membership on the plan lets its
 * people into each, every area inside it and every tool in them, and through the areas above it on the way
 * in. None is every area. Whoever may change a plan sets them.
 */
final readonly class SetPlanAreas
{
    /**
     * @param  PlanAccessLimits  $limits  The areas a plan grants.
     * @param  PlanAnswers  $answers  The plan's answer.
     */
    public function __construct(
        private PlanAccessLimits $limits,
        private PlanAnswers $answers,
    ) {}

    /**
     * Set them.
     *
     * @param  SetPlanAreasRequest  $request  The areas.
     * @param  PlanRecord  $planId  The plan the path named.
     * @return Plan|Refusal A refusal with code `malformed` for an area given twice, or `unknownReference`
     *                      naming `areaIds.<its place>` for an id that is no area, or a retired area the plan
     *                      does not grant already.
     */
    public function __invoke(SetPlanAreasRequest $request, PlanRecord $planId): Plan|Refusal
    {
        $plan = $this->limits->setAreas($planId, $request->areaIds());

        return $plan instanceof Refusal ? $plan : $this->answers->one($plan);
    }
}
