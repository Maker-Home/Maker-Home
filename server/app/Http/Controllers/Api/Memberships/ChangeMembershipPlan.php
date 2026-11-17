<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Memberships;

use App\Contracts\People\PersonRecords;
use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Memberships\PlanChangeTimeframe;
use App\Http\Requests\Memberships\ChangeMembershipPlanRequest;
use App\Http\Resources\Memberships\MembershipPlanChange;
use App\Models\Memberships\Membership;
use App\Services\Memberships\MembershipPlanChanges;
use App\Services\Memberships\MembershipPlans;
use App\Services\Memberships\PlanService;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Change a membership's plan (docs/design.md MEM-7, PAY-38 to PAY-44): a client calls it when the payer, or
 * an admin acting for them, confirms the change its review page showed, with the plan and the day it takes
 * effect as the preview gave them. A change to a dearer plan of the same term length is made at once: one
 * invoice of two lines is raised, the credit for the old plan's days still to come and the charge for the
 * new plan over the same days, and the difference is charged to the payer's saved payment method by the
 * worker. The change is pending until the charge settles, which the client follows by `chargeId` with
 * readCharge: the plan changes when it succeeds, and when it fails or is dropped the plan stays, the invoice is
 * voided whole and the payer is told why. Any other change, cheaper, the same price, or between monthly and
 * yearly, is scheduled for the next billing day: nothing is charged now, that renewal is at the new price, and
 * it can be removed until then (removeMembershipPlanChange). The billing day never moves. The payer is asked no
 * reauthentication, since the change is shown first; an admin is asked a recent one, and an admin who orders a
 * charge for the payer holds the permission to charge any invoice as well. A repeat with the same idempotency
 * key answers the first change.
 */
final readonly class ChangeMembershipPlan
{
    /**
     * @param  PlanService  $plans  The plan named.
     * @param  MembershipPlanChanges  $changes  Makes the change.
     * @param  MembershipPlans  $views  Reads it back for the answer.
     * @param  PermissionAnswer  $permissions  Whether the caller may choose any plan, and charge for another.
     * @param  PersonRecords  $people  Who asks.
     */
    public function __construct(
        private PlanService $plans,
        private MembershipPlanChanges $changes,
        private MembershipPlans $views,
        private PermissionAnswer $permissions,
        private PersonRecords $people,
    ) {}

    /**
     * Change it.
     *
     * @param  ChangeMembershipPlanRequest  $request  The plan and the day.
     * @param  Membership  $membershipId  The membership the path named.
     * @return MembershipPlanChange|Refusal A refusal: `inChargeElsewhere` for a membership the import source
     *                                      bills; `membershipEnded`; `notRenewing` for one canceled or
     *                                      assigned; `notInGoodStanding`; `planChangeWaiting` where a change
     *                                      is pending or scheduled; `malformed` naming `planId` for the plan it
     *                                      is on, or `effectiveOn` for a day that is not the one the change
     *                                      takes effect on; `termLengthChangesOnBillingDay` for a change
     *                                      between monthly and yearly asked for another day than the next
     *                                      billing day; `unknownReference` naming `planId` for a plan the
     *                                      caller may not choose; `stillDependedOn` for a plan too small for
     *                                      the household; `permissionMissing` for an admin who may not charge
     *                                      the payer; what the price quote, the ledger and the charger refuse,
     *                                      `noSavedMethod` among them.
     */
    public function __invoke(ChangeMembershipPlanRequest $request, Membership $membershipId): MembershipPlanChange|Refusal
    {
        $caller = Caller::of($request);
        $by = $caller->personId === null ? null : $this->people->find($caller->personId->value);
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $plan = $this->plans->find($request->planId());
        if ($plan === null) {
            return new Refusal(RefusalCode::UnknownReference, 'That plan is not offered.', 'planId names no plan.', ['planId' => 'No such plan.']);
        }
        $anyPlan = $this->permissions->holdsForEveryRecord($caller, Permission::MembersMembershipAssign) === true;
        $preview = $this->changes->preview($membershipId, $plan, $anyPlan);
        if ($preview instanceof Refusal) {
            return $preview;
        }
        if ($preview->timeframe === PlanChangeTimeframe::Now && $preview->dueNow() > 0 && $preview->payer->id !== $by->id) {
            $everyRecord = $this->permissions->holdsForEveryRecord($caller, Permission::MoneyInvoicePay);
            if ($everyRecord !== true) {
                return $everyRecord;
            }
        }
        $change = $this->changes->change($membershipId, $plan, $request->effectiveOn(), $by, $anyPlan);

        return $change instanceof Refusal ? $change : MembershipPlanChange::of($this->views->views([$change])[0]);
    }
}
