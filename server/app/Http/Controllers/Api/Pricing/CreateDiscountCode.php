<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Pricing;

use App\Http\Requests\Pricing\CreateDiscountCodeRequest;
use App\Http\Resources\Pricing\DiscountCode;
use App\Services\Pricing\DiscountCodes;
use App\Support\Refusal;

/**
 * Make a discount code (docs/design.md PAY-17, R187): the code, its words, what it takes off, an amount or
 * a share, and its limits. What it takes off never changes after; a lower price for one sponsored member
 * is a code for that one person. Two requests making one code at once make it once, and the other is
 * answered that it is taken.
 */
final readonly class CreateDiscountCode
{
    /**
     * @param  DiscountCodes  $codes  The codes.
     */
    public function __construct(private DiscountCodes $codes) {}

    /**
     * Make it.
     *
     * @param  CreateDiscountCodeRequest  $request  The code's facts.
     * @return DiscountCode|Refusal A refusal: `codeTaken` naming `code` for a code there is already, in any
     *                              case; `invalidArgument` naming `endsOn` for an end before its start;
     *                              `currencyRefused` naming `amountOff` for an amount in another currency
     *                              than the organization's; `unknownReference` naming `forPersonId` for a
     *                              person not on file or merged into another.
     */
    public function __invoke(CreateDiscountCodeRequest $request): DiscountCode|Refusal
    {
        $code = $this->codes->create($request->code());

        return $code instanceof Refusal ? $code : DiscountCode::of($code, 0, $request->code()->forPerson?->publicId()->value, $request->code()->affiliationType);
    }
}
