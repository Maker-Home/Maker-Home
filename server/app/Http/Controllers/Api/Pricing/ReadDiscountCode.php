<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Pricing;

use App\Http\Resources\Pricing\DiscountCodeWithClaims;
use App\Models\Pricing\DiscountCode as DiscountCodeRecord;
use App\Services\Pricing\DiscountCodeResources;

/**
 * Read a discount code (docs/design.md PAY-17): what it takes off, its limits, how many times it is used,
 * and its newest claims that stand, the newest first, each with the order that holds it and whether it
 * counts as a use, so a use an order holds for good can be seen and freed. Every claim of the code, an old
 * one past the newest included, is listed by listDiscountCodeClaims.
 */
final readonly class ReadDiscountCode
{
    /**
     * @param  DiscountCodeResources  $resources  The code as its read answers it.
     */
    public function __construct(private DiscountCodeResources $resources) {}

    /**
     * The code.
     *
     * @param  DiscountCodeRecord  $discountCodeId  The code the path names.
     */
    public function __invoke(DiscountCodeRecord $discountCodeId): DiscountCodeWithClaims
    {
        return $this->resources->one($discountCodeId);
    }
}
