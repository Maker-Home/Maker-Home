<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Pricing;

use App\Http\Resources\Pricing\DiscountCodeWithClaims;
use App\Models\Pricing\DiscountCode as DiscountCodeRecord;
use App\Services\Pricing\DiscountCodeResources;
use App\Services\Pricing\DiscountCodes;

/**
 * End a discount code at once and for good (PAY-17), as a code that leaked is stopped: no quote or claim takes
 * it from then on, whatever its days say, and the uses claimed stand. It stays on record, listed with its claims,
 * and is never begun again. One ended already is answered as it stands. It answers the code as its read gives it,
 * with its claims and its new tag.
 */
final readonly class EndDiscountCode
{
    /**
     * @param  DiscountCodes  $codes  The codes.
     * @param  DiscountCodeResources  $resources  The answer, as the code's read gives it.
     */
    public function __construct(private DiscountCodes $codes, private DiscountCodeResources $resources) {}

    /**
     * End it.
     *
     * @param  DiscountCodeRecord  $discountCodeId  The code the path names.
     */
    public function __invoke(DiscountCodeRecord $discountCodeId): DiscountCodeWithClaims
    {
        return $this->resources->one($this->codes->end($discountCodeId));
    }
}
