<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Memberships;

use App\Http\Resources\Memberships\Membership;
use App\Models\Memberships\Membership as MembershipRecord;
use App\Models\Memberships\MembershipPlanChange;
use App\Services\Memberships\MembershipPlanChanges;
use App\Services\Memberships\MembershipService;
use App\Support\Refusal;

/**
 * Remove a change of plan scheduled for the next billing day (docs/design.md MEM-7, PAY-41): a client calls it
 * when the payer, or an admin acting for them, chooses to keep the current plan. The membership then renews
 * at the plan it is on. One removed already, applied or failed is answered as it stands, so the same press made
 * twice is one. A change made at once cannot be removed while its charge is under way. The answer is the
 * membership as its read gives it.
 */
final readonly class RemoveMembershipPlanChange
{
    /**
     * @param  MembershipPlanChanges  $changes  Removes it.
     * @param  MembershipService  $views  Reads the membership back for the answer.
     */
    public function __construct(
        private MembershipPlanChanges $changes,
        private MembershipService $views,
    ) {}

    /**
     * Remove it.
     *
     * @param  MembershipRecord  $membershipId  The membership the path named.
     * @param  MembershipPlanChange  $planChangeId  The change the path named, of that membership.
     * @return Membership|Refusal A refusal with code `paymentUnderWay` for a change whose charge is not settled.
     */
    public function __invoke(MembershipRecord $membershipId, MembershipPlanChange $planChangeId): Membership|Refusal
    {
        $removed = $this->changes->remove($membershipId, $planChangeId);
        if ($removed instanceof Refusal) {
            return $removed;
        }
        $membershipId->refresh();

        return Membership::of($this->views->views([$membershipId])[0]);
    }
}
