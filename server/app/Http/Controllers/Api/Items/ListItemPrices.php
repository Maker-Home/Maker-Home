<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Items;

use App\Enums\Catalogue\Permission;
use App\Http\Requests\Items\ListItemPricesRequest;
use App\Http\Resources\Items\ItemPrice;
use App\Models\Items\Item as ItemRecord;
use App\Models\Items\ItemPrice as ItemPriceRecord;
use App\Services\Items\ItemResources;
use App\Services\Items\Items;
use App\Services\Permissions\RecordPermissions;
use App\Support\Api\Caller;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List an item's prices (SVC-1, SVC-3), once before monthly before yearly: those it is offered at now, which
 * its read gives too, and those taken off, which a recurring item that names one keeps. A client that shows what
 * an item is or was offered at reads it. Anyone may list the prices of an item that is offered now, and
 * is given those offered; a caller who may manage items lists any item's, those taken off among them. Any
 * other caller is refused an item not offered, naming `members.item.edit`, as its read refuses it. Held whole
 * and paged by the shared pager: an item's prices are read in one statement.
 */
final readonly class ListItemPrices
{
    /**
     * @param  Items  $items  The item's prices.
     * @param  ItemResources  $resources  Whether the caller manages items.
     * @param  CursorPager  $pager  Pages the list.
     */
    public function __construct(
        private Items $items,
        private ItemResources $resources,
        private CursorPager $pager,
    ) {}

    /**
     * One page of the prices.
     *
     * @param  ListItemPricesRequest  $request  The filter and the page.
     * @param  ItemRecord  $itemId  The item the path names.
     * @return Page<ItemPrice>|Refusal A refusal with code `permissionMissing` naming `members.item.edit` for an
     *                                 item not offered, to a caller who may not manage items; `invalidArgument`
     *                                 for a cursor this list did not give.
     */
    public function __invoke(ListItemPricesRequest $request, ItemRecord $itemId): Page|Refusal
    {
        $whole = $this->resources->wholeFor(Caller::of($request));
        if (! $whole && ! $itemId->offered) {
            return RecordPermissions::notPermitted($request, Permission::MembersItemEdit);
        }
        $offered = $request->offered();
        $prices = array_values(array_filter($this->items->termsOf([$itemId])[$itemId->id] ?? [], static fn (ItemPriceRecord $price): bool => ($whole || $price->offered) && ($offered === null || $price->offered === $offered)));
        $sliced = $this->pager->slice($prices, $request->page(), static fn (ItemPriceRecord $price): string => $price->publicId()->value, boundTo: 'itemPrices:'.$itemId->public_id.':'.($offered === null ? '' : ($offered ? 'offered' : 'off')));
        if ($sliced instanceof Refusal) {
            return $sliced;
        }

        return $sliced->withItems(array_map(static fn (ItemPriceRecord $price): ItemPrice => ItemPrice::of($price), $sliced->items));
    }
}
