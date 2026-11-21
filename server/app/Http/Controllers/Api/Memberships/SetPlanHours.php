<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Memberships;

use App\Http\Requests\Hours\SetHoursRequest;
use App\Http\Resources\Memberships\Plan;
use App\Models\Memberships\Plan as PlanRecord;
use App\Services\Memberships\PlanAccessLimits;
use App\Services\Memberships\PlanAnswers;
use App\Support\Refusal;

/**
 * Set a plan's weekly hours (docs/design.md MEM-3, ACC-16, PRM-2), sent whole: the periods a membership on the
 * plan lets its people in. None is every hour. Whoever may change a plan sets them.
 */
final readonly class SetPlanHours
{
    /**
     * @param  PlanAccessLimits  $limits  A plan's hours.
     * @param  PlanAnswers  $answers  The plan's answer.
     */
    public function __construct(
        private PlanAccessLimits $limits,
        private PlanAnswers $answers,
    ) {}

    /**
     * Set them.
     *
     * @param  SetHoursRequest  $request  The periods.
     * @param  PlanRecord  $planId  The plan the path named.
     * @return Plan|Refusal A refusal with code `malformed` naming the period's field at fault for a time not
     *                      as `HH:MM`, a period that does not close after it opens, or two of one day that
     *                      overlap.
     */
    public function __invoke(SetHoursRequest $request, PlanRecord $planId): Plan|Refusal
    {
        $hours = $request->hours();
        if ($hours instanceof Refusal) {
            return $hours;
        }

        return $this->answers->one($this->limits->setHours($planId, $hours));
    }
}
