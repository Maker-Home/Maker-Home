<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Pricing;

use App\Http\Resources\Pricing\DiscountCode;
use App\Http\Resources\Pricing\DiscountCodeClaim;
use App\Http\Resources\Pricing\DiscountCodeWithClaims;
use App\Models\Pricing\DiscountCode as DiscountCodeRecord;
use App\Services\Pricing\DiscountCodes;
use App\Services\Pricing\DiscountRedemptions;

/**
 * Read a discount code (docs/design.md PAY-17): what it takes off, its limits, how many times it is used,
 * and its newest claims that stand, the newest first, each with the order that holds it and whether it
 * counts as a use, so a use an order holds for good can be seen and freed. Every claim of the code, an old
 * one past the newest included, is listed by listDiscountCodeClaims.
 */
final readonly class ReadDiscountCode
{
    /**
     * @param  DiscountCodes  $codes  The codes.
     * @param  DiscountRedemptions  $redemptions  The code's claims.
     */
    public function __construct(
        private DiscountCodes $codes,
        private DiscountRedemptions $redemptions,
    ) {}

    /**
     * The code.
     *
     * @param  DiscountCodeRecord  $discountCodeId  The code the path names.
     */
    public function __invoke(DiscountCodeRecord $discountCodeId): DiscountCodeWithClaims
    {
        $standing = $this->redemptions->standingClaims($discountCodeId);
        $ids = $this->redemptions->publicIdsOf(array_map(static fn (array $each): object => $each['claim'], $standing));
        $claims = array_map(static fn (array $each): DiscountCodeClaim => DiscountCodeClaim::of($each['claim'], $ids[$each['claim']->id], $each['counts']), $standing);

        return DiscountCodeWithClaims::of(
            DiscountCode::of($discountCodeId, $this->codes->usesOf([$discountCodeId])[$discountCodeId->id], $this->codes->forPersonPublicId($discountCodeId)),
            $claims,
        );
    }
}
