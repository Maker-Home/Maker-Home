<?php

declare(strict_types=1);

namespace App\Services\Pricing;

use App\Http\Resources\Pricing\DiscountCode;
use App\Models\Pricing\DiscountCode as DiscountCodeRecord;

/**
 * A discount code as its read answers it (PAY-17): what it takes off, its limits and how many times it is used.
 * The read and the check of a change's `If-Match` (API-26) both build it here.
 */
final readonly class DiscountCodeResources
{
    /**
     * @param  DiscountCodes  $codes  The codes, with how many times each is used.
     */
    public function __construct(
        private DiscountCodes $codes,
    ) {}

    /**
     * The code as it stands.
     */
    public function one(DiscountCodeRecord $code): DiscountCode
    {
        return DiscountCode::of($code, $this->codes->usesOf([$code])[$code->id], $this->codes->forPersonPublicId($code), $this->codes->affiliationTypeOf($code));
    }
}
