<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Memberships;

use App\ApiClient\ApiClient;
use App\ApiClient\FreeMonthGrantList;
use App\ApiClient\Membership;
use App\ApiClient\MembershipPerson;
use App\ApiClient\PermissionKey;
use App\ApiClient\PlanChangeState;
use App\ApiClient\Refusal;
use App\ApiClient\RenewalHoldReason;
use App\ApiClient\Standing;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Services\Api\RefusalsForPeople;
use App\Services\Portal\PlanPeopleSection;
use App\Support\Admin\IdempotencyKeys;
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
 * brought it (MIG-25, MIG-29). The form that ends one that has not ended, assigned or paid for
 * ({@see EndMembership}) is how a wrong assignment is undone, for a holder of the permission to assign
 * memberships. A paid membership whose renewal is on hold because its last term was refunded or voided
 * says so, and offers to resume it ({@see ResumeRenewal}), for whoever may run billing, and beside it the
 * end (PAY-6, PAY-10, R567). Each press is drawn disabled, with the kit's sentence, for a person who lacks
 * its permission, and left out where the membership's state rules it out: each `may` flag is the
 * permission alone, and the state is a flag of its own. A holder of the permission to change memberships is offered to cancel
 * one that renews for its payer ({@see CancelMembership}), and to keep one canceled that has not ended
 * ({@see ReactivateMembership}), as the member is offered on their own page (MEM-9), and to change its plan
 * ({@see ShowChangeMembershipPlan}), or cancel a change scheduled for the end of the paid term
 * ({@see CancelPlanChange}) (MEM-7, PAY-41). Where the API gives the plan's people, to an admin who may add them, it
 * draws them with the payer's own presses: Add a person, Send again and Remove (MEM-2, {@see PlanPeopleSection}).
 * Its free months (PAY-73) are a card of their own: how many are left, and the grants as the API lists
 * them, newest first, with Take back on one none of whose months is used ({@see TakeBackFreeMonths}).
 * Give free months ({@see GiveFreeMonths}) stands with the membership's other acts, for a holder of the
 * permission to assign memberships, and is drawn disabled, with the server's own sentence, where the
 * server would refuse it: the caller's own membership or their household's, as far as the read names
 * the people on it, one lapsed or ended, and one that does not renew.
 * Each press of the page acts in place, and redraws every part that shows the membership
 * ({@see self::FROM_HEAD}, {@see self::FROM_STATE}).
 */
final readonly class ShowMembership
{
    /**
     * The parts of the page a press in its header redraws (public/assets/parts.js): Cancel membership and
     * End membership there. Each press on the page changes the one membership, so each redraws every part
     * that shows it: the header with its standing and its actions, the lines under it (a change of plan
     * that waits, a cancellation, a hold on renewal), the summary, the details and the plan's people,
     * whose card is drawn only where the API gives them.
     */
    public const string FROM_HEAD = 'membershipHead membershipState membershipSummary membershipFacts membershipPeople';

    /** The same parts, for a press in the lines under the header: Keep membership, Resume renewal, Cancel change and the end beside a hold. */
    public const string FROM_STATE = 'membershipState membershipHead membershipSummary membershipFacts membershipPeople';

    /** The parts Give free months redraws: the header it is pressed in, with its box, and the card of free months. */
    public const string FROM_GIVE = 'membershipHead membershipFreeMonths';

    /** The part Take back redraws: the card of free months it is pressed in. */
    public const string FROM_FREE_MONTHS = 'membershipFreeMonths';

    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $pages  The page for a refusal.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  Factory  $views  Blade.
     * @param  PlanPeopleSection  $planPeople  The people on the plan, for an admin who may add them.
     * @param  RefusalsForPeople  $refusals  A refusal of the free months' list as a person reads it.
     * @param  IdempotencyKeys  $keys  The key Give free months carries, so a second press gives nothing twice.
     */
    public function __construct(
        private ApiClient $api,
        private AdminAnswers $pages,
        private CurrentPerson $access,
        private Factory $views,
        private PlanPeopleSection $planPeople,
        private RefusalsForPeople $refusals,
        private IdempotencyKeys $keys,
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
        $grants = $this->api->listFreeMonthGrants($membershipId);

        return new Response($this->views->make('admin.memberships.show', [
            'membership' => $membership,
            'mayEnd' => $this->access->holds(PermissionKey::MembersMembershipAssign),
            'endable' => $membership->standing !== Standing::Ended && $membership->inChargeElsewhere !== true,
            'heldFor' => self::heldFor($membership),
            'mayResume' => $this->access->holds(PermissionKey::MoneyBillingRun),
            'mayChange' => $this->access->holds(PermissionKey::MembersMembershipChange),
            'cancelable' => MembershipChoices::mayCancel($membership),
            'keepable' => MembershipChoices::isCanceled($membership) && $membership->inChargeElsewhere !== true,
            'planChangeable' => MembershipChoices::mayChangePlan($membership),
            'planChangeCancelable' => $membership->pendingPlanChange?->state === PlanChangeState::Scheduled,
            'planPeople' => $this->planPeople->values($request, $membership, false),
            'grants' => $grants instanceof FreeMonthGrantList ? $grants : null,
            'grantsRefused' => $grants instanceof Refusal ? $this->refusals->forPerson($grants, 'listFreeMonthGrants') : null,
            'mayGive' => $this->access->holds(PermissionKey::MembersMembershipAssign),
            'notGivable' => $this->notGivable($membership),
            'giveKey' => $this->keys->forForm($request, GiveFreeMonths::FORM),
        ])->render());
    }

    /**
     * Why the server would refuse to give this membership free months, in its own words; null where it
     * would give them as far as the read tells. The caller's own membership, or one whose people the read
     * names them among, comes first, then one lapsed or ended, then one sponsored or canceled, the order
     * the server checks them in. A household the read does not name its people for is the server's to refuse.
     *
     * @param  Membership  $membership  The membership as read.
     */
    private function notGivable(Membership $membership): ?string
    {
        $me = $this->access->id();
        $mine = $me !== null && ($membership->person->id === $me || in_array($me, array_map(static fn (MembershipPerson $person): string => $person->person->id, $membership->people ?? []), true));
        if ($mine) {
            return 'You can\'t give free months to your own membership. Another admin does.';
        }
        if ($membership->standing === Standing::Ended || $membership->standing === Standing::Lapsed) {
            return 'You can\'t give free months to a membership that has lapsed or ended.';
        }
        if ($membership->assignedWithoutCharge || $membership->canceledAt !== null) {
            return 'You can\'t give free months to a membership that does not renew.';
        }

        return null;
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
