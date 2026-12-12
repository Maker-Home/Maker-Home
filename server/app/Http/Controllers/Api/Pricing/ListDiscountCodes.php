<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Pricing;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Pricing\DiscountCode;
use App\Http\Resources\Pricing\DiscountCodeList;
use App\Services\Pricing\DiscountCodes;
use App\Support\Refusal;

/**
 * List the discount codes (docs/design.md PAY-17): every code, ended ones included, the newest first,
 * each with how many times it is used.
 */
final readonly class ListDiscountCodes
{
    /**
     * @param  DiscountCodes  $codes  The codes.
     */
    public function __construct(private DiscountCodes $codes) {}

    /**
     * One page of the codes.
     *
     * @param  PagedListRequest  $request  The page.
     * @return DiscountCodeList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request): DiscountCodeList|Refusal
    {
        $page = $this->codes->page($request->page());
        if ($page instanceof Refusal) {
            return $page;
        }
        $uses = $this->codes->usesOf($page->items);
        $items = [];
        foreach ($page->items as $code) {
            $items[] = DiscountCode::of($code, $uses[$code->id], $this->codes->forPersonPublicId($code), $this->codes->affiliationTypeOf($code));
        }

        return new DiscountCodeList($items, $page->nextCursor, $page->previousCursor, $page->totalSize, $page->totalSizeIsMore);
    }
}
