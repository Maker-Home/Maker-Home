<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Memberships;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Http\Resources\Memberships\Plan;
use App\Models\Memberships\Plan as PlanRecord;
use App\Services\Joining\MembershipJoins;
use App\Services\Memberships\PlanAnswers;
use App\Services\Permissions\RecordPermissions;
use App\Support\Api\Caller;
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
     * @param  PermissionAnswer  $permissions  Whether the caller sees every plan.
     * @param  PlanAnswers  $answers  The plan's answer.
     */
    public function __construct(
        private PermissionAnswer $permissions,
        private PlanAnswers $answers,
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
        if (! MembershipJoins::joinsOnline($planId) && $this->permissions->forOperation(Caller::of($request), Permission::MembersPlanView) !== true) {
            return RecordPermissions::notPermitted($request, Permission::MembersPlanView);
        }

        return $this->answers->one($planId);
    }
}
