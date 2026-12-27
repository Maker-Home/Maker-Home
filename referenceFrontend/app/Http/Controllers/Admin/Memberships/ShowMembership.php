<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Memberships;

use App\ApiClient\ApiPool;
use App\ApiClient\FreeMonthGrantList;
use App\ApiClient\Membership;
use App\ApiClient\MembershipInclude;
use App\ApiClient\MembershipPerson;
use App\ApiClient\MembershipStatus;
use App\ApiClient\PlanChangeState;
use App\ApiClient\Refusal;
use App\ApiClient\Relationship;
use App\ApiClient\RenewalHoldReason;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Services\Api\RefusalsForPeople;
use App\Services\Portal\PlanPeopleSection;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\Relationships;
use App\Support\Portal\MembershipChoices;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/memberships/{membershipId}`: one membership, a page under the record head with no Save, its
 * acts in the head's More and Switch plan where Save would stand, with its free months and the plan's
 * people as sections of their own (MEM-6, MEM-11, MEM-9, MEM-7, MEM-2, PAY-6, PAY-10, PAY-41, PAY-73,
 * MIG-25, MIG-29, R207).
 *
 * A membership that covers a household is answered as its payer's, so the page names the household and the
 * person who pays for it. While the import source is in charge of its dates and standing they are shown
 * read-only, with the reason and when the source last brought it. Each act is drawn disabled, with the
 * kit's sentence, for a person who lacks its permission, and left out where the membership's state rules
 * it out: each `may` flag is the permission alone, and the state is a flag of its own. Give free months is
 * drawn disabled with the server's own sentence where the server would refuse it: the caller's own
 * membership or their household's, as far as the read names the people on it, one lapsed or ended, and
 * one that does not renew. The plan's people are drawn where the API gives them, to an admin who may add
 * them, with the payer's own presses. Each press acts in place, comes back to the page as it was opened,
 * and redraws every part that shows the membership; a refusal is drawn in the press's box opened again,
 * or, for a press with no box or one not drawn, as the page's notice. No list holds memberships, so the
 * head has Back alone: to the page it was opened from, where that is another page of the admin screens,
 * and to the membership's person otherwise, which Back names.
 */
final readonly class ShowMembership
{
    /**
     * The parts of the page a press in the head's More redraws. Each changes the one membership, so each
     * redraws every part that shows it: the head with its standing and its acts, the lines under it (a change
     * of plan that waits, a cancellation, a hold on renewal, a refusal said as the page's notice), the summary,
     * the details and the plan's people, whose card is drawn only where the API gives them.
     */
    public const string FROM_HEAD = 'membershipHead membershipState membershipSummary membershipFacts membershipPeople';

    /** The parts Give free months redraws: the head it is pressed in, with its box, the lines under it, where its refusal is said where its box is not drawn, and the card of free months. */
    public const string FROM_GIVE = 'membershipHead membershipState membershipFreeMonths';

    /** The part Take back redraws: the card of free months it is pressed in. */
    public const string FROM_FREE_MONTHS = 'membershipFreeMonths';

    /**
     * @param  AdminResponses  $pages  The page for a refusal.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  PlanPeopleSection  $planPeople  The people on the plan, for an admin who may add them.
     * @param  RefusalsForPeople  $refusals  A refusal of the free months' list as a person reads it.
     * @param  IdempotencyKeys  $keys  The key Give free months carries, so a second press gives nothing twice.
     * @param  UrlGenerator  $urls  The person's page, which Back leads to.
     */
    public function __construct(
        private ApiPool $pool,
        private AdminResponses $pages,
        private CurrentPerson $access,
        private Factory $views,
        private PlanPeopleSection $planPeople,
        private RefusalsForPeople $refusals,
        private IdempotencyKeys $keys,
        private UrlGenerator $urls,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, for the keys of a form refused.
     * @param  string  $membershipId  The membership's id, from the path.
     */
    public function __invoke(Request $request, string $membershipId): Response|RedirectResponse
    {
        $opened = OpenedFrom::redirect($request);
        if ($opened !== null) {
            return $opened;
        }
        $this->access->token();
        $membership = $this->pool->readMembership($membershipId, MembershipInclude::Invitations->value)->answer();
        if ($membership instanceof Refusal) {
            return $this->pages->refusedPage($membership, 'readMembership', 'Membership');
        }
        // Once the membership is given, its free months and its plan, together.
        $askedPlan = $this->planPeople->ask($membership);
        $grants = $this->pool->listFreeMonthGrants($membershipId)->answer();
        $relationships = Relationships::named($this->access->id(), [Relationship::Own->value => [$membership->person->id]]);
        $endable = $membership->status !== MembershipStatus::Ended && $membership->inChargeElsewhere !== true;
        $cancelable = MembershipChoices::mayCancel($membership);
        $notGivable = $this->notGivable($membership);
        $heldFor = self::heldFor($membership);

        return new Response($this->views->make('admin.memberships.show', [
            'membership' => $membership,
            'steps' => OpenedFrom::backAlone($request, $this->urls->route('admin.people.show', ['personId' => $membership->person->id]), $membership->person->name),
            'kept' => OpenedFrom::kept($request),
            'endable' => $endable,
            'heldFor' => $heldFor,
            'cancelable' => $cancelable,
            'keepable' => MembershipChoices::isCanceled($membership) && $membership->inChargeElsewhere !== true,
            'planChangeable' => MembershipChoices::mayChangePlan($membership),
            'planChangeCancelable' => $membership->pendingPlanChange?->state === PlanChangeState::Scheduled,
            // Where a press's box is drawn, its refusal is drawn in it, opened again; elsewhere as the page's notice.
            'boxDrawn' => [
                CancelMembership::FORM => $cancelable && $this->access->mayCallAs('cancelMembership', $relationships),
                EndMembership::FORM => $endable && $this->access->mayCall('endMembership'),
                GiveFreeMonths::FORM => $notGivable === null && $this->access->mayCall('giveFreeMonths'),
                ResumeRenewal::FORM => $heldFor !== null && $this->access->mayCall('clearRenewalHold'),
            ],
            'planPeople' => $this->planPeople->values($request, $membership, false, $askedPlan),
            'grants' => $grants instanceof FreeMonthGrantList ? $grants : null,
            'grantsRefused' => $grants instanceof Refusal ? $this->refusals->forPerson($grants, 'listFreeMonthGrants') : null,
            'mayGive' => $this->access->mayCall('giveFreeMonths'),
            'notGivable' => $notGivable,
            'giveKey' => $this->keys->forForm($request, GiveFreeMonths::FORM),
            'relationships' => $relationships,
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
        if ($membership->status === MembershipStatus::Ended || $membership->status === MembershipStatus::Lapsed) {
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
