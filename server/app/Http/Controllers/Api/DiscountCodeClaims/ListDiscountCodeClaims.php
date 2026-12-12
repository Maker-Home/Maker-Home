<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\DiscountCodeClaims;

use App\Http\Requests\DiscountCodeClaims\ListDiscountCodeClaimsRequest;
use App\Http\Resources\Pricing\DiscountCodeClaim;
use App\Http\Resources\Pricing\DiscountCodeClaimList;
use App\Models\Pricing\DiscountCode;
use App\Services\Pricing\DiscountRedemptions;
use App\Support\Refusal;

/**
 * List a discount code's claims (docs/design.md PAY-17): every use an order claimed, released ones
 * included, the newest first, each with the order that holds it and whether it counts as a use now, or
 * only the claims of one order. So a claim stranded by an order that never ended is found and freed
 * however old it is and however many claims the code has.
 */
final readonly class ListDiscountCodeClaims
{
    /**
     * @param  DiscountRedemptions  $redemptions  The code's claims.
     */
    public function __construct(private DiscountRedemptions $redemptions) {}

    /**
     * One page of the claims.
     *
     * @param  ListDiscountCodeClaimsRequest  $request  The filter and the page.
     * @param  DiscountCode  $discountCodeId  The code the path names.
     * @return DiscountCodeClaimList|Refusal A refusal with code `invalidArgument` for a cursor this list did not
     *                                       give.
     */
    public function __invoke(ListDiscountCodeClaimsRequest $request, DiscountCode $discountCodeId): DiscountCodeClaimList|Refusal
    {
        $page = $this->redemptions->claimsPage($discountCodeId, $request->orderReference(), $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }
        $ids = $this->redemptions->publicIdsOf(array_map(static fn (array $each): object => $each['claim'], $page->items));

        return new DiscountCodeClaimList(
            array_map(static fn (array $each): DiscountCodeClaim => DiscountCodeClaim::of($each['claim'], $ids[$each['claim']->id], $each['counts']), $page->items),
            $page->nextCursor,
            $page->previousCursor,
            $page->totalSize,
            $page->totalSizeIsMore,
        );
    }
}
