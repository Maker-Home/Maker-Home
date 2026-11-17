<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Memberships;

use App\ApiClient\ApiClient;
use App\ApiClient\Membership;
use App\ApiClient\PermissionKey;
use App\ApiClient\PlanChangeState;
use App\ApiClient\Refusal;
use App\ApiClient\RenewalHoldReason;
use App\ApiClient\Standing;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Services\Portal\PlanPeopleSection;
use App\Support\Portal\MembershipChoices;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/memberships/{membershipId}`: one membership (docs/design.md MEM-6, MEM-11, readMembership):
 * its plan, its dates, its standing as the API derives it, why an admin assigned it where one did and
 * why one ended it early where one did. A membership that covers a household is answered as its payer's
 * (R207), so the page names the household and the person who pays for it. While the import source is in
 * charge of its dates and standing they are shown read-only, with the reason and when the source last
 * brought it (MIG-25, MIG-29). A holder of the permission to assign memberships is offered the form that
 * ends one that has not ended, assigned or paid for ({@see EndMembership}), which is how a wrong
 * assignment is undone. A paid membership whose renewal is on hold because its last term was refunded
 * or voided says so, and offers, to whoever may run billing, to resume it ({@see ResumeRenewal}), and
 * beside it the end (PAY-6, PAY-10, R567). A holder of the permission to change memberships is offered to cancel
 * one that renews for its payer ({@see CancelMembership}), and to keep one canceled that has not ended
 * ({@see ReactivateMembership}), as the member is offered on their own page (MEM-9), and to change its plan
 * ({@see ShowChangeMembershipPlan}), or cancel a change scheduled for the end of the paid term
 * ({@see CancelPlanChange}) (MEM-7, PAY-41). Where the API gives the plan's people, to an admin who may add them, it
 * draws them with the payer's own presses: Add a person, Send again and Remove (MEM-2, {@see PlanPeopleSection}).
 */
final readonly class ShowMembership
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $pages  The page for a refusal.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  Factory  $views  Blade.
     * @param  PlanPeopleSection  $planPeople  The people on the plan, for an admin who may add them.
     */
    public function __construct(
        private ApiClient $api,
        private AdminAnswers $pages,
        private CurrentPerson $access,
        private Factory $views,
        private PlanPeopleSection $planPeople,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, for the keys of a form refused.
     * @param  string  $membershipId  The membership's id, from the path.
     */
    public function __invoke(Request $request, string $membershipId): Response
    {
        $membership = $this->api->readMembership($membershipId);
        if ($membership instanceof Refusal) {
            return $this->pages->refusedPage($membership, 'readMembership', 'Membership');
        }

        return new Response($this->views->make('admin.memberships.show', [
            'membership' => $membership,
            'mayEnd' => $membership->standing !== Standing::Ended && $membership->inChargeElsewhere !== true && $this->access->holds(PermissionKey::MembersMembershipAssign),
            'heldFor' => self::heldFor($membership),
            'mayResume' => $this->access->holds(PermissionKey::MoneyBillingRun),
            'mayCancel' => MembershipChoices::mayCancel($membership) && $this->access->holds(PermissionKey::MembersMembershipChange),
            'mayKeep' => MembershipChoices::isCanceled($membership) && $membership->inChargeElsewhere !== true && $this->access->holds(PermissionKey::MembersMembershipChange),
            'mayChangePlan' => MembershipChoices::mayChangePlan($membership) && $this->access->holds(PermissionKey::MembersMembershipChange),
            'mayCancelPlanChange' => $membership->pendingPlanChange?->state === PlanChangeState::Scheduled && $this->access->holds(PermissionKey::MembersMembershipChange),
            'planPeople' => $this->planPeople->values($request, $membership, false),
        ])->render());
    }

    /**
     * Why the renewal is on hold until an admin resumes it or the membership ends: the last term refunded
     * whole or voided whole, the refund first where both hold; null where neither does. A hold for a
     * subscription the payment company still runs is the member's to move, and is not resumed here.
     *
     * @param  Membership  $membership  The membership as read.
     */
    private static function heldFor(Membership $membership): ?RenewalHoldReason
    {
        foreach ([RenewalHoldReason::TermRefunded, RenewalHoldReason::TermVoided] as $reason) {
            if (in_array($reason, $membership->renewalHoldReasons ?? [], true)) {
                return $reason;
            }
        }

        return null;
    }
}
