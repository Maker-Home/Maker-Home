<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Memberships;

use App\Contracts\PermissionAnswer;
use App\Contracts\ReauthenticationVerifier;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Http\Requests\Memberships\ChangeMembershipPlanRequest;
use App\Http\Resources\Memberships\MembershipPlanChange;
use App\Models\Memberships\Membership;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\Memberships\MembershipPlanChanges;
use App\Services\Memberships\MembershipPlans;
use App\Services\Memberships\PlanService;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Api\TokenChoice;
use App\Support\Refusal;

/**
 * Change a membership's plan (docs/design.md MEM-7, PAY-38 to PAY-44, D306): a client calls it when the
 * payer, or an admin acting for them, confirms the change its review page showed, with the plan and the day it
 * takes effect as the preview gave them. A move up, to a dearer plan or from monthly to yearly, and a move to
 * a plan of the same price and term length, are made at once: one invoice of two lines is raised, the credit
 * for the old plan's days still to come and the charge for the new plan over the same days, or over a whole
 * year from today for monthly to yearly, and the difference is charged to the payer's saved payment method by
 * the worker. The change is pending until the charge settles, which the client follows by `chargeId` with
 * readCharge: the plan changes when it succeeds, and when it fails or is dropped the plan stays, the invoice is
 * voided whole and the payer is told why. A change that owes nothing is applied at once. A move down, to a
 * cheaper plan or from yearly to monthly, is made only by a caller who may change another person's
 * membership, and the person themselves is refused `permissionMissing`; the caller chooses `takesEffect`:
 * `termEnd` schedules it for the day after the paid-through day, with nothing given back, that renewal at the
 * new price, and it can be removed until then (removeMembershipPlanChange); `now` applies it at once, and what
 * its invoice gives back is refunded, as far as it can be, to the payment method that paid the present term,
 * in the same act, and the rest is left to the payer as credit. The caller sends `refundAmount`, the amount the
 * preview's `now.refundAmount` showed, and the change is refused as malformed where that has moved. The refund
 * is ordered and confirmed with the change and followed by `refundOrderId` with readRefundOrder; while it is
 * under way the credit it pays out is held, and where it fails the credit stays as the payer's credit and the plan
 * stays changed. A change of term length made at once makes today the account's billing day. The payer is
 * asked no reauthentication, since the change is shown first; an admin is asked a recent one, and an admin who
 * orders a charge for the payer holds the permission to charge any invoice as well. Where anything is
 * refunded, the caller holds the permission to refund a payment and has given a recent reauthentication, on
 * their own membership as well. A change sends what the preview showed it charges, `expectedTotal`: its
 * `price.total` where that is above nothing, and 0 for a move down or a change that charges nothing; where what
 * it would charge now is not that amount it is refused `priceChanged` with the new total, and nothing is
 * written or charged. A repeat with the same idempotency key answers the first change.
 */
final readonly class ChangeMembershipPlan
{
    /** The operation, as the contract names it, which a recent reauthentication is asked for. */
    private const string OPERATION_ID = 'changeMembershipPlan';

    /**
     * @param  PlanService  $plans  The plan named.
     * @param  MembershipPlanChanges  $changes  Makes the change.
     * @param  MembershipPlans  $views  Reads it back for the answer.
     * @param  PermissionAnswer  $permissions  Whether the caller may choose any plan, make a move down, and charge for another.
     * @param  ActedByCaller  $actors  Who asks: the caller's person, or an integration key.
     * @param  KeyColumns  $keyColumns  Whether the records a change writes keep the key yet.
     * @param  ReauthenticationVerifier  $reauthentications  Whether a recent reauthentication was given, for a refund to the caller's own payment method.
     */
    public function __construct(
        private PlanService $plans,
        private MembershipPlanChanges $changes,
        private MembershipPlans $views,
        private PermissionAnswer $permissions,
        private ActedByCaller $actors,
        private KeyColumns $keyColumns,
        private ReauthenticationVerifier $reauthentications,
    ) {}

    /**
     * Change it.
     *
     * @param  ChangeMembershipPlanRequest  $request  The plan, how a move down takes effect, and the day.
     * @param  Membership  $membershipId  The membership the path named.
     * @return MembershipPlanChange|Refusal A refusal: `unavailable` for a key while the update that keeps
     *                                      it has not run; `inChargeElsewhere` for a membership the import source
     *                                      bills; `membershipEnded`; `notRenewing` for one canceled or
     *                                      assigned; `notInGoodStanding`; `planChangeWaiting` where a change
     *                                      is pending or scheduled; `malformed` naming `planId` for the plan it
     *                                      is on, `takesEffect` where a move down names no way or another
     *                                      change names one, or `effectiveOn` for a day that is not the one the
     *                                      change takes effect on; `priceChanged` where what it would charge is
     *                                      not expectedTotal; `unknownReference` naming `planId` for a
     *                                      plan the caller may not choose; `stillDependedOn` for a plan too
     *                                      small for the household; `permissionMissing` for a move down by a
     *                                      caller who may not change another person's membership, or an admin
     *                                      who may not charge the payer, or who may not refund a payment where
     *                                      refundAmount is above nothing; `reauthenticationNeeded` where it is
     *                                      above nothing and no recent reauthentication was given; what the
     *                                      price quote, the ledger, the charger and the refunds part refuse,
     *                                      `noSavedMethod`, `refundUnderWay`, `refundTooLarge`,
     *                                      `paymentDisputed` and `partRefundNotOffered` among them.
     */
    public function __invoke(ChangeMembershipPlanRequest $request, Membership $membershipId): MembershipPlanChange|Refusal
    {
        $caller = Caller::of($request);
        $by = $this->actors->of($caller);
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $pending = $this->keyColumns->refusal($by, 'change plans', ['membership_plan_changes.requested_by_integration_key_id', 'charges.ordered_by_integration_key_id', 'refund_orders.ordered_by_integration_key_id', 'refunds.made_by_integration_key_id', 'refund_orders.confirmed_by_integration_key_id']);
        if ($pending !== null) {
            return $pending;
        }
        $plan = $this->plans->find($request->planId());
        if ($plan === null) {
            return new Refusal(RefusalCode::UnknownReference, 'That plan is not offered.', 'planId names no plan.', ['planId' => 'No such plan.']);
        }
        $anyPlan = $this->permissions->holdsForEveryRecord($caller, Permission::MembersMembershipCreate) === true;
        $mayMoveDown = $this->permissions->holdsForEveryRecord($caller, Permission::MembersMembershipPlanChangeCreate);
        $preview = $this->changes->preview($membershipId, $plan, $anyPlan, $mayMoveDown);
        if ($preview instanceof Refusal) {
            return $preview;
        }
        // A personal token its person narrowed pays and refunds only where it was given money's changing (API-18).
        $unpaid = $preview->dueNow() > 0 ? TokenChoice::refusal($caller, Permission::MoneyInvoicePay, true) : null;
        if ($unpaid !== null) {
            return $unpaid;
        }
        if ($preview->dueNow() > 0 && ! $by->isPerson($preview->payer)) {
            $everyRecord = $this->permissions->holdsForEveryRecord($caller, Permission::MoneyInvoicePay);
            if ($everyRecord !== true) {
                return $everyRecord;
            }
        }
        $refundAmount = $request->refundAmount();
        if ($refundAmount !== null && $refundAmount->amount > 0) {
            // A refund is the refunds part's act: its permission, and a recent reauthentication, an admin's own membership included.
            $mayRefund = TokenChoice::refusal($caller, Permission::MoneyRefundOrderCreate, true) ?? $this->permissions->holdsForEveryRecord($caller, Permission::MoneyRefundOrderCreate);
            if ($mayRefund !== true) {
                return $mayRefund;
            }
            if (! $this->reauthentications->hasReauthentication($caller, Reauthentication::Recent, self::OPERATION_ID, [$membershipId->public_id])) {
                return StandardRefusals::reauthenticationNeeded();
            }
        }
        $change = $this->changes->change($membershipId, $plan, $request->takesEffect(), $request->effectiveOn(), $refundAmount, $request->expectedTotal(), $by, $anyPlan, $mayMoveDown);

        return $change instanceof Refusal ? $change : MembershipPlanChange::of($this->views->views([$change])[0]);
    }
}
