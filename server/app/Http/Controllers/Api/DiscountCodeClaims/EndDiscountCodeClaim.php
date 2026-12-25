<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\DiscountCodeClaims;

use App\Http\Resources\Pricing\DiscountCodeClaim;
use App\Models\Pricing\DiscountRedemption;
use App\Services\Pricing\DiscountRedemptions;

/**
 * End a claim of a discount code (PAY-17), releasing it, so the use its order holds is free again: for a claim
 * whose order will never be charged and never ends. It is audited as every change is, and a claim released
 * already is answered as it is. The order is not changed: an order charged after its claim is released is
 * charged at the price it was given.
 */
final readonly class EndDiscountCodeClaim
{
    /**
     * @param  DiscountRedemptions  $redemptions  The claims.
     */
    public function __construct(private DiscountRedemptions $redemptions) {}

    /** Release it. */
    public function __invoke(DiscountRedemption $discountCodeClaimId): DiscountCodeClaim
    {
        $claim = $this->redemptions->releaseClaim($discountCodeClaimId);

        return DiscountCodeClaim::of($claim, $this->redemptions->publicIdsOf([$claim])[$claim->id], false);
    }
}
