<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Memberships;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Http\Resources\Memberships\Membership;
use App\Models\Memberships\Membership as MembershipRecord;
use App\Models\Memberships\MembershipPlanChange;
use App\Services\Memberships\MembershipPlanChanges;
use App\Services\Memberships\MembershipService;
use App\Support\Api\Caller;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Remove a change of plan scheduled for the end of the paid term (docs/design.md MEM-7, PAY-41, D306): a
 * client calls it when an admin cancels a move down they let the member finish the paid term with, the only
 * change ever scheduled. The membership then renews at the plan it is on. Only a caller who may change another
 * person's membership removes one, and the person themselves is refused `permissionMissing`. One removed
 * already, applied or failed is answered as it stands, so the same press made twice is one. A change made at
 * once cannot be removed while its charge is under way. The answer is the membership as its read gives it.
 */
final readonly class RemoveMembershipPlanChange
{
    /**
     * @param  MembershipPlanChanges  $changes  Removes it.
     * @param  MembershipService  $views  Reads the membership back for the answer.
     * @param  PermissionAnswer  $permissions  Whether the caller may change another person's membership.
     */
    public function __construct(
        private MembershipPlanChanges $changes,
        private MembershipService $views,
        private PermissionAnswer $permissions,
    ) {}

    /**
     * Remove it.
     *
     * @param  Request  $request  The request.
     * @param  MembershipRecord  $membershipId  The membership the path named.
     * @param  MembershipPlanChange  $planChangeId  The change the path named, of that membership.
     * @return Membership|Refusal A refusal with code `permissionMissing` for a caller who may not change
     *                            another person's membership, or `paymentUnderWay` for a change whose charge
     *                            is not settled.
     */
    public function __invoke(Request $request, MembershipRecord $membershipId, MembershipPlanChange $planChangeId): Membership|Refusal
    {
        $mayRemove = $this->permissions->holdsForEveryRecord(Caller::of($request), Permission::MembersMembershipChange);
        if ($mayRemove instanceof Refusal) {
            return $mayRemove;
        }
        $removed = $this->changes->remove($membershipId, $planChangeId);
        if ($removed instanceof Refusal) {
            return $removed;
        }
        $membershipId->refresh();

        return Membership::of($this->views->views([$membershipId])[0]);
    }
}
