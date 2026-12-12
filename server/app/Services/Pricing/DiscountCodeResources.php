<?php

declare(strict_types=1);

namespace App\Services\Pricing;

use App\Http\Resources\Pricing\DiscountCode;
use App\Http\Resources\Pricing\DiscountCodeClaim;
use App\Http\Resources\Pricing\DiscountCodeWithClaims;
use App\Models\Pricing\DiscountCode as DiscountCodeRecord;

/**
 * A discount code as its read answers it (docs/design.md PAY-17): what it takes off, its limits, how many
 * times it is used, and its newest claims that stand, each with whether it counts as a use. The read and the
 * check of a change's `If-Match` (API-26) both build it here.
 */
final readonly class DiscountCodeResources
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
     * The code with its claims that stand.
     *
     * @param  DiscountCodeRecord  $code  The code.
     */
    public function one(DiscountCodeRecord $code): DiscountCodeWithClaims
    {
        $standing = $this->redemptions->standingClaims($code);
        $ids = $this->redemptions->publicIdsOf(array_map(static fn (array $each): object => $each['claim'], $standing));
        $claims = array_map(static fn (array $each): DiscountCodeClaim => DiscountCodeClaim::of($each['claim'], $ids[$each['claim']->id], $each['counts']), $standing);

        return DiscountCodeWithClaims::of(
            DiscountCode::of($code, $this->codes->usesOf([$code])[$code->id], $this->codes->forPersonPublicId($code), $this->codes->affiliationTypeOf($code)),
            $claims,
        );
    }
}
