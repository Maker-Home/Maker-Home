<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\DiscountCodeClaims;

use App\Http\Resources\Pricing\DiscountCodeClaim;
use App\Models\Pricing\DiscountRedemption;
use App\Services\Pricing\DiscountRedemptions;

/**
 * Release a claim of a discount code (docs/design.md PAY-17), so the use its order holds is free again:
 * for a claim whose order will never be charged and never ends, as an admin finds it on the code. It is
 * audited as every change is, and a claim released already is answered as it is. The order is not
 * changed: an order charged after its claim is released is charged at the price it was given.
 */
final readonly class ReleaseDiscountCodeClaim
{
    /**
     * @param  DiscountRedemptions  $redemptions  The claims.
     */
    public function __construct(private DiscountRedemptions $redemptions) {}

    /**
     * Release it.
     *
     * @param  DiscountRedemption  $discountCodeClaimId  The claim the path names.
     */
    public function __invoke(DiscountRedemption $discountCodeClaimId): DiscountCodeClaim
    {
        $claim = $this->redemptions->releaseClaim($discountCodeClaimId);

        return DiscountCodeClaim::of($claim, $this->redemptions->publicIdsOf([$claim])[$claim->id], false);
    }
}
