<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Pricing;

use App\Http\Resources\Lists\ListNeighbor;
use App\Http\Resources\Lists\ListNeighbors;
use App\Models\Pricing\DiscountCode;
use App\Services\Pricing\DiscountCodes;

/**
 * Read where a discount code stands in the list of discount codes (docs/design.md ADM-1, PAY-17): the codes
 * before and after it in the list's own order, the newest first, its place and the total, so that a code's
 * page can step through the list. The list takes no filter and shows every caller who may read it every
 * code, ended ones included, so the read takes no field and is read as the list is, under its permission,
 * from the one query both call ({@see DiscountCodes::neighbors()}). Each neighbor is named by its code, as
 * the list's row gives it. The list is worked out afresh and nothing is kept.
 */
final readonly class ReadDiscountCodeNeighbors
{
    /**
     * @param  DiscountCodes  $codes  The list.
     */
    public function __construct(private DiscountCodes $codes) {}

    /**
     * The code's place.
     *
     * @param  DiscountCode  $discountCodeId  The code the path named.
     */
    public function __invoke(DiscountCode $discountCodeId): ListNeighbors
    {
        $neighbors = $this->codes->neighbors($discountCodeId);

        return ListNeighbors::of($neighbors->map(static fn (DiscountCode $code): ListNeighbor => new ListNeighbor($code->publicId(), $code->code)));
    }
}
