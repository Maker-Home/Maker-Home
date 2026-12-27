<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\DiscountCodeClaims;

use App\Http\Requests\DiscountCodeClaims\ListDiscountCodeClaimsRequest;
use App\Http\Resources\Pricing\DiscountCodeClaimList;
use App\Models\Pricing\DiscountCode;
use App\Services\Pricing\DiscountCodeClaimsInclude;
use App\Support\Refusal;

/**
 * List a discount code's claims (PAY-17): every use an order claimed, released ones
 * included, the newest first, each with the order that holds it and whether it counts as a use now, or
 * only the claims of one order, or only those released or not. So a claim stranded by an order that never ended
 * is found and freed however old it is and however many claims the code has. The code's read gives the first
 * page of those that stand as an include, and an admin's page of the code goes on from its cursor.
 */
final readonly class ListDiscountCodeClaims
{
    /**
     * @param  DiscountCodeClaimsInclude  $claims  The code's claims, paged as the code's include pages them.
     */
    public function __construct(private DiscountCodeClaimsInclude $claims) {}

    /**
     * One page of the claims.
     *
     * @return DiscountCodeClaimList|Refusal A refusal with code `invalidArgument` for a cursor this list did not
     *                                       give.
     */
    public function __invoke(ListDiscountCodeClaimsRequest $request, DiscountCode $discountCodeId): DiscountCodeClaimList|Refusal
    {
        return $this->claims->page($discountCodeId, $request->page(), $request->orderReference(), $request->released());
    }
}
