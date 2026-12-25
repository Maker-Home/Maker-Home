<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Pricing;

use App\Http\Requests\Pricing\ChangeDiscountCodeRequest;
use App\Http\Resources\Pricing\DiscountCodeWithClaims;
use App\Models\Pricing\DiscountCode as DiscountCodeRecord;
use App\Services\Pricing\DiscountCodeResources;
use App\Services\Pricing\DiscountCodes;
use App\Support\Refusal;

/**
 * Change a discount code's words, limits and end (PAY-17), never what it takes off. A limit
 * lowered below the uses already claimed leaves those uses standing and refuses the next. To end a code
 * after a day, its last day is set; to stop it at once, as a code that leaked is stopped, it is ended now,
 * and no quote or claim takes it from then on. An ended code is never begun again. It answers the code as its
 * read gives it, with its claims and its new tag.
 */
final readonly class ChangeDiscountCode
{
    /**
     * @param  DiscountCodes  $codes  The codes.
     * @param  DiscountCodeResources  $resources  The answer, as the code's read gives it.
     */
    public function __construct(private DiscountCodes $codes, private DiscountCodeResources $resources) {}

    /**
     * Change it.
     *
     * @param  ChangeDiscountCodeRequest  $request  What changes.
     * @param  DiscountCodeRecord  $discountCodeId  The code the path names.
     * @return DiscountCodeWithClaims|Refusal A refusal: `invalidArgument` naming `endsOn` for an end before its start;
     *                                        `unknownReference` naming `forPersonId` for a person not on file or
     *                                        merged into another.
     */
    public function __invoke(ChangeDiscountCodeRequest $request, DiscountCodeRecord $discountCodeId): DiscountCodeWithClaims|Refusal
    {
        $code = $this->codes->change($discountCodeId, $request->change());
        if ($code instanceof Refusal) {
            return $code;
        }

        return $this->resources->one($code);
    }
}
