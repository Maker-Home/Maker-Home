<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Memberships;

use App\Http\Resources\Memberships\Plan;
use App\Models\Memberships\Plan as PlanRecord;
use App\Services\Memberships\PlanListVisibility;
use App\Services\Memberships\PlanResources;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Read one plan (docs/design.md MEM-3, MEM-4, R581): the admins' plan page, and the join form once a plan
 * is chosen.
 *
 * Anyone may call it. A caller who holds `members.plan.view` may read every plan, since a plan is never
 * removed and the plan a membership names can always be read. Any other caller is refused a plan that is not
 * joined online, one the public cannot buy or that needs approval, naming `members.plan.view`. An id
 * that names no plan is not found.
 */
final readonly class ReadPlan
{
    /**
     * @param  PlanListVisibility  $visibility  Whether the caller is given the plan.
     * @param  PlanResources  $resources  The plan's answer.
     */
    public function __construct(
        private PlanListVisibility $visibility,
        private PlanResources $resources,
    ) {}

    /**
     * The plan.
     *
     * @param  Request  $request  The call.
     * @param  PlanRecord  $planId  The plan the path named.
     * @return Plan|Refusal A refusal with code `permissionMissing` naming `members.plan.view` for a plan the caller
     *                      may not be given.
     */
    public function __invoke(Request $request, PlanRecord $planId): Plan|Refusal
    {
        return $this->visibility->refusalToRead($request, $planId) ?? $this->resources->one($planId);
    }
}
