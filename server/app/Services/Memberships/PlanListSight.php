<?php

declare(strict_types=1);

namespace App\Services\Memberships;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Models\Memberships\Plan;
use App\Services\Joining\MembershipJoins;
use App\Services\Permissions\RecordPermissions;
use App\Support\Api\Caller;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Which plans a caller is given (docs/design.md MEM-3, MEM-4, ADM-1, R581): the one answer for the list of
 * plans, a plan's read and a plan's place in the list. A caller who holds `members.plan.view` is given every
 * plan made; any other caller, a visitor among them, the plans joined online, which the public can buy and
 * which need no approval, and is refused any other plan, naming that permission, the refusal counted as a
 * security event as every refusal of a site's own judgement is.
 */
final readonly class PlanListSight
{
    /**
     * @param  PermissionAnswer  $permissions  Whether the caller sees every plan.
     */
    public function __construct(
        private PermissionAnswer $permissions,
    ) {}

    /**
     * Whether the caller is given every plan; false where they are given only the plans joined online.
     *
     * @param  Caller  $caller  The caller.
     */
    public function everyPlan(Caller $caller): bool
    {
        return $this->permissions->forOperation($caller, Permission::MembersPlanView) === true;
    }

    /**
     * The refusal of a plan the caller is not given; null where they are given it.
     *
     * @param  Request  $request  The call.
     * @param  Plan  $plan  The plan the path named.
     * @return ?Refusal A refusal with code `permissionMissing` naming `members.plan.view` for a plan not joined
     *                  online, to a caller who is not given every plan.
     */
    public function refusalToRead(Request $request, Plan $plan): ?Refusal
    {
        if (MembershipJoins::joinsOnline($plan) || $this->everyPlan(Caller::of($request))) {
            return null;
        }

        return RecordPermissions::notPermitted($request, Permission::MembersPlanView);
    }
}
