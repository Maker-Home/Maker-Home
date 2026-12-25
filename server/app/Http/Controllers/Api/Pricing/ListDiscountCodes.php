<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Pricing;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Pricing\DiscountCode;
use App\Http\Resources\Pricing\DiscountCodeList;
use App\Services\Pricing\DiscountCodes;
use App\Support\Refusal;

/**
 * List the discount codes (PAY-17): every code, ended ones included, the newest first,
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
        $codes = $page->items;
        $uses = $this->codes->usesOf($codes);
        $people = $this->codes->forPersonPublicIds($codes);
        $types = $this->codes->affiliationTypesOf($codes);
        $items = [];
        foreach ($codes as $code) {
            $items[] = DiscountCode::of($code, $uses[$code->id], $people[$code->id], $types[$code->id]);
        }

        return new DiscountCodeList($items, $page->nextCursor, $page->previousCursor, $page->totalSize, $page->totalSizeIsMore);
    }
}
