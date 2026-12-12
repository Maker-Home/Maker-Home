<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Pricing;

use App\Http\Requests\Pricing\ChangeDiscountCodeRequest;
use App\Http\Resources\Pricing\DiscountCode;
use App\Models\Pricing\DiscountCode as DiscountCodeRecord;
use App\Services\Pricing\DiscountCodes;
use App\Support\Refusal;

/**
 * Change a discount code's words, limits and end (docs/design.md PAY-17), never what it takes off. A limit
 * lowered below the uses already claimed leaves those uses standing and refuses the next. To end a code
 * after a day, its last day is set; to stop it at once, as a code that leaked is stopped, it is ended now,
 * and no quote or claim takes it from then on. An ended code is never begun again.
 */
final readonly class ChangeDiscountCode
{
    /**
     * @param  DiscountCodes  $codes  The codes.
     */
    public function __construct(private DiscountCodes $codes) {}

    /**
     * Change it.
     *
     * @param  ChangeDiscountCodeRequest  $request  What changes.
     * @param  DiscountCodeRecord  $discountCodeId  The code the path names.
     * @return DiscountCode|Refusal A refusal: `invalidArgument` naming `endsOn` for an end before its start;
     *                              `unknownReference` naming `forPersonId` for a person not on file or
     *                              merged into another.
     */
    public function __invoke(ChangeDiscountCodeRequest $request, DiscountCodeRecord $discountCodeId): DiscountCode|Refusal
    {
        $code = $this->codes->change($discountCodeId, $request->change());
        if ($code instanceof Refusal) {
            return $code;
        }

        return DiscountCode::of($code, $this->codes->usesOf([$code])[$code->id], $this->codes->forPersonPublicId($code), $this->codes->affiliationTypeOf($code));
    }
}
