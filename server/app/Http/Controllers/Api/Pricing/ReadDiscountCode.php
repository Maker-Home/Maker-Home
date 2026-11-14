<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Pricing;

use App\Http\Resources\Pricing\DiscountCode;
use App\Models\Pricing\DiscountCode as DiscountCodeRecord;
use App\Services\Pricing\DiscountCodes;

/**
 * Read a discount code (docs/design.md PAY-17): what it takes off, its limits and how many times it is
 * used.
 */
final readonly class ReadDiscountCode
{
    /**
     * @param  DiscountCodes  $codes  The codes.
     */
    public function __construct(private DiscountCodes $codes) {}

    /**
     * The code.
     *
     * @param  DiscountCodeRecord  $discountCodeId  The code the path names.
     */
    public function __invoke(DiscountCodeRecord $discountCodeId): DiscountCode
    {
        return DiscountCode::of($discountCodeId, $this->codes->usesOf([$discountCodeId])[$discountCodeId->id], $this->codes->forPersonPublicId($discountCodeId));
    }
}
