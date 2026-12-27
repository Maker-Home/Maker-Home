<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Memberships;

use App\Http\Requests\Memberships\ReadMembershipRequest;
use App\Http\Resources\Memberships\Membership;
use App\Models\Memberships\Membership as MembershipRecord;
use App\Services\Includes\IncludeReader;
use App\Services\Memberships\MembershipService;
use App\Support\Api\Caller;

/**
 * Read one membership (MEM-6, PRM-15): its plan, its dates, and its standing derived
 * now. A member reads their own; who else may read it is the permission function's. The standing is
 * never stored: it is worked out as it is read from the membership's paid spans, its plan's
 * grace period and the holder's suspensions.
 *
 * A caller names in `include` what to give beside it (API-25): the invitations to take a place on its plan, the
 * first page of listMembershipInvitations, given to a caller who may add people to the plan. The answer then
 * carries `included`, `includable` and `includeWaiting`; without `include` the membership alone is answered.
 */
final readonly class ReadMembership
{
    /**
     * @param  MembershipService  $memberships  The memberships.
     * @param  IncludeReader  $includes  Gives the includes named.
     */
    public function __construct(
        private MembershipService $memberships,
        private IncludeReader $includes,
    ) {}

    /**
     * The membership.
     *
     * @param  ReadMembershipRequest  $request  The includes named, and the caller.
     * @param  MembershipRecord  $membershipId  The membership the path named.
     */
    public function __invoke(ReadMembershipRequest $request, MembershipRecord $membershipId): Membership
    {
        $answer = Membership::of($this->memberships->views([$membershipId])[0]);

        return $request->sentInclude() ? $answer->withIncluded($this->includes->read(Caller::of($request), $membershipId, $membershipId->publicId(), $request->includes())) : $answer;
    }
}
