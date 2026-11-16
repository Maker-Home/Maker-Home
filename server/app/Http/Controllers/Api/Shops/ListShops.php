<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Shops;

use App\Contracts\Permissions\LimitedReach;
use App\Enums\Catalogue\HoldingLimitKind;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Shops\Shop;
use App\Services\Shops\Shops;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List the shops (docs/design.md ACC-29, D126): every shop the caller may see, retired ones included, by
 * name. The Shops page reads it, and so do the forms that ask which shop a tool, an area or hardware
 * belongs to. A shop steward is given their own shop alone.
 */
final readonly class ListShops
{
    /**
     * @param  Shops  $shops  The shops.
     * @param  LimitedReach  $limits  Which shops a limited caller reaches.
     */
    public function __construct(
        private Shops $shops,
        private LimitedReach $limits,
    ) {}

    /**
     * One page of the shops.
     *
     * @param  PagedListRequest  $request  The page.
     * @return Page<Shop>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request): Page|Refusal
    {
        $within = $this->limits->limitedTo(Caller::of($request), Permission::AccessShopView, HoldingLimitKind::Shop);
        $page = $this->shops->page($request->page(), $within);
        if ($page instanceof Refusal) {
            return $page;
        }

        return new Page(array_map(Shop::of(...), $page->items), $page->nextCursor);
    }
}
