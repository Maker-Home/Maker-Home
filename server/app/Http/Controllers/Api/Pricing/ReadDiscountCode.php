<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Pricing;

use App\Http\Requests\Pricing\ReadDiscountCodeRequest;
use App\Http\Resources\Pricing\DiscountCode;
use App\Models\Pricing\DiscountCode as DiscountCodeRecord;
use App\Services\Includes\IncludeReader;
use App\Services\Pricing\DiscountCodeResources;
use App\Support\Api\Caller;

/**
 * Read a discount code (PAY-17): what it takes off, its limits and how many times it is used.
 *
 * A caller names in `include` what to give beside it (API-25): its claims that stand, the newest first, each with
 * the order that holds it and whether it counts as a use, so a use an order holds for good can be seen and freed:
 * the first page of listDiscountCodeClaims kept to those not released, which lists every claim of the code besides.
 * The answer then carries `included`, `includable` and `includeWaiting`; without `include` the code alone is
 * answered.
 */
final readonly class ReadDiscountCode
{
    /**
     * @param  DiscountCodeResources  $resources  The code as its read answers it.
     * @param  IncludeReader  $includes  Gives the includes named.
     */
    public function __construct(
        private DiscountCodeResources $resources,
        private IncludeReader $includes,
    ) {}

    /**
     * The code.
     *
     * @param  ReadDiscountCodeRequest  $request  The includes named, and the caller.
     * @param  DiscountCodeRecord  $discountCodeId  The code the path names.
     */
    public function __invoke(ReadDiscountCodeRequest $request, DiscountCodeRecord $discountCodeId): DiscountCode
    {
        $answer = $this->resources->one($discountCodeId);

        return $request->sentInclude() ? $answer->withIncluded($this->includes->read(Caller::of($request), $discountCodeId, $discountCodeId->publicId(), $request->includes())) : $answer;
    }
}
