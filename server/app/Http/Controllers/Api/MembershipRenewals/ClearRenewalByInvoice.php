<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\MembershipRenewals;

use App\Http\Resources\Memberships\Membership as MembershipResource;
use App\Models\Memberships\Membership;
use App\Services\Billing\RenewalsByInvoice;
use App\Services\Memberships\MembershipService;
use Illuminate\Http\Request;

/**
 * Have a membership that renews by invoice be charged again (docs/design.md MIG-27): from its next billing
 * day on, what falls due for it is charged to its payer's saved method. Clearing it again changes nothing.
 * It is made from the membership as the caller read it (API-26), and answers the membership as its read
 * gives it, with its new tag.
 */
final readonly class ClearRenewalByInvoice
{
    /**
     * @param  RenewalsByInvoice  $renewals  Writes the change.
     * @param  MembershipService  $memberships  The membership as its read answers it.
     */
    public function __construct(private RenewalsByInvoice $renewals, private MembershipService $memberships) {}

    /**
     * Clear it.
     *
     * @param  Request  $request  The call, which takes no input.
     * @param  Membership  $membershipId  The membership the path named.
     */
    public function __invoke(Request $request, Membership $membershipId): MembershipResource
    {
        $this->renewals->change($membershipId, false);

        return MembershipResource::of($this->memberships->views([$membershipId])[0]);
    }
}
