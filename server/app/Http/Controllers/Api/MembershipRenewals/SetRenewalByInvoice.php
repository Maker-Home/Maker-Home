<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\MembershipRenewals;

use App\Http\Resources\Memberships\Membership as MembershipResource;
use App\Models\Memberships\Membership;
use App\Services\Billing\RenewalsByInvoice;
use App\Services\Memberships\MembershipService;
use Illuminate\Http\Request;

/**
 * Have a membership renew by invoice (docs/design.md MIG-27, PAY-13): from its next billing day on, what
 * falls due for it is invoiced and told to its payer, who pays it by cash, by check or by a transfer, and
 * nothing of it is charged to a saved method. Setting it again changes nothing.
 * It is made from the membership as the caller read it (API-26), and answers the membership as its read
 * gives it, with its new tag.
 */
final readonly class SetRenewalByInvoice
{
    /**
     * @param  RenewalsByInvoice  $renewals  Writes the change.
     * @param  MembershipService  $memberships  The membership as its read answers it.
     */
    public function __construct(private RenewalsByInvoice $renewals, private MembershipService $memberships) {}

    /**
     * Set it.
     *
     * @param  Request  $request  The call, which takes no input.
     * @param  Membership  $membershipId  The membership the path named.
     */
    public function __invoke(Request $request, Membership $membershipId): MembershipResource
    {
        $this->renewals->change($membershipId, true);

        return MembershipResource::of($this->memberships->views([$membershipId])[0]);
    }
}
