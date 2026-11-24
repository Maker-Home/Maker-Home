<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Memberships;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Http\Requests\Memberships\PreviewMembershipPlanChangeRequest;
use App\Http\Resources\Memberships\MembershipPlanChangePreview;
use App\Models\Memberships\Membership;
use App\Services\Memberships\MembershipPlanChanges;
use App\Services\Memberships\PlanService;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Ask what changing a membership's plan would do (docs/design.md MEM-7, PAY-39, PAY-41, PAY-42, D306): a
 * client's review page calls it once the payer, or an admin acting for them, has chosen a plan, before they
 * confirm. It answers which way the change goes, and for the change made today the credit for the old plan's
 * days still to come, the charge for the new plan over the same days, or over a whole new term where the term
 * length changes, and their total. A move up or the same takes effect today, and the total is charged now. A
 * move down is answered both ways, for an admin to choose: the day it takes effect at the end of the paid term,
 * with nothing given back, and what a change made today gives back and where it goes. Then the next renewal
 * and its price. Nothing is written and nothing is charged. It refuses as changeMembershipPlan does: a move
 * down asked by a caller who may not change another person's membership is refused `permissionMissing`.
 */
final readonly class PreviewMembershipPlanChange
{
    /**
     * @param  PlanService  $plans  The plan named.
     * @param  MembershipPlanChanges  $changes  Works out the change.
     * @param  PermissionAnswer  $permissions  Whether the caller may choose any plan, and make a move down.
     */
    public function __construct(
        private PlanService $plans,
        private MembershipPlanChanges $changes,
        private PermissionAnswer $permissions,
    ) {}

    /**
     * The preview.
     *
     * @param  PreviewMembershipPlanChangeRequest  $request  The plan.
     * @param  Membership  $membershipId  The membership the path named.
     * @return MembershipPlanChangePreview|Refusal A refusal: `inChargeElsewhere` for a membership the import
     *                                             source bills; `membershipEnded`; `notRenewing` for one
     *                                             canceled or assigned; `notInGoodStanding`;
     *                                             `planChangeWaiting`; `malformed` naming `planId` for the plan
     *                                             it is on; `unknownReference` naming `planId` for a plan the
     *                                             caller may not choose; `stillDependedOn` for a plan too small
     *                                             for the household; `permissionMissing` for a move down
     *                                             asked by a caller who may not change another person's
     *                                             membership; what the price quote refuses.
     */
    public function __invoke(PreviewMembershipPlanChangeRequest $request, Membership $membershipId): MembershipPlanChangePreview|Refusal
    {
        $plan = $this->plans->find($request->planId());
        if ($plan === null) {
            return new Refusal(RefusalCode::UnknownReference, 'That plan is not offered.', 'planId names no plan.', ['planId' => 'No such plan.']);
        }
        $caller = Caller::of($request);
        $anyPlan = $this->permissions->holdsForEveryRecord($caller, Permission::MembersMembershipCreate) === true;
        $preview = $this->changes->preview($membershipId, $plan, $anyPlan, $this->permissions->holdsForEveryRecord($caller, Permission::MembersMembershipPlanChangePreview));

        return $preview instanceof Refusal ? $preview : MembershipPlanChangePreview::of($preview);
    }
}
