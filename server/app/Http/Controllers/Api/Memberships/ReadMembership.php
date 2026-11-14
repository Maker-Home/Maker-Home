<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Memberships;

use App\Http\Resources\Memberships\Membership;
use App\Models\Memberships\Membership as MembershipRecord;
use App\Services\Memberships\MembershipService;

/**
 * Read one membership (docs/design.md MEM-6, PRM-15): its plan, its dates, and its standing derived
 * now. A member reads their own; who else may read it is the permission function's. The standing is
 * never stored: it is worked out as it is read from the membership's paid spans, its pauses, its plan's
 * grace period and the holder's suspensions.
 */
final readonly class ReadMembership
{
    /**
     * @param  MembershipService  $memberships  The memberships.
     */
    public function __construct(private MembershipService $memberships) {}

    /**
     * The membership.
     *
     * @param  MembershipRecord  $membershipId  The membership the path named.
     */
    public function __invoke(MembershipRecord $membershipId): Membership
    {
        return Membership::of($this->memberships->views([$membershipId])[0]);
    }
}
