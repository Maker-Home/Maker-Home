<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Billing;

use App\Http\Resources\Billing\BillingRenewalByInvoice;
use App\Models\Memberships\Membership;
use App\Services\Billing\RenewalsByInvoice;
use Illuminate\Http\Request;

/**
 * Have a membership that renews by invoice be charged again (docs/design.md MIG-27): from its next billing
 * day on, what falls due for it is charged to its payer's saved method. Clearing it again changes nothing.
 */
final readonly class ClearRenewalByInvoice
{
    /**
     * @param  RenewalsByInvoice  $renewals  Writes the change.
     */
    public function __construct(private RenewalsByInvoice $renewals) {}

    /**
     * Clear it.
     *
     * @param  Request  $request  The call, which takes no input.
     * @param  Membership  $membershipId  The membership the path named.
     */
    public function __invoke(Request $request, Membership $membershipId): BillingRenewalByInvoice
    {
        $this->renewals->change($membershipId, false);

        return $this->renewals->answer($membershipId);
    }
}
