<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Memberships;

use App\Http\Resources\Memberships\Plan;
use App\Models\Memberships\Plan as PlanRecord;

/**
 * Read one plan (docs/design.md MEM-3).
 */
final readonly class ReadPlan
{
    /**
     * The plan.
     *
     * @param  PlanRecord  $planId  The plan the path named.
     */
    public function __invoke(PlanRecord $planId): Plan
    {
        return Plan::of($planId);
    }
}
