<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Items;

use App\Http\Requests\Items\ChangeItemRequest;
use App\Http\Resources\Items\Item;
use App\Models\Items\Item as ItemRecord;
use App\Services\Items\ItemResources;
use App\Services\Items\Items;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Change an extra item (docs/design.md SVC-1, SVC-3): its name, its terms and their prices, who may
 * take it, its grace, or whether it is offered; its tax class is the tax table's (setItemTaxClass). The terms sent are set whole: a
 * length left out is taken off and kept. A price changed is a new price, offered to new takes and
 * assignments from now; a holding already made keeps the price it was taken at, its next terms
 * included, and is neither ended nor charged by this.
 */
final readonly class ChangeItem
{
    /**
     * @param  Items  $items  The items.
     * @param  ItemResources  $resources  The answer.
     */
    public function __construct(
        private Items $items,
        private ItemResources $resources,
    ) {}

    /**
     * Change it.
     *
     * @param  ChangeItemRequest  $request  What changes.
     * @param  ItemRecord  $itemId  The item the path names.
     * @return Item|Refusal A refusal with code `currencyRefused` naming `terms` for a price in another
     *                      currency than the organization's; `invalidArgument` naming `pictureIds` for a list
     *                      that is not exactly the item's pictures.
     */
    public function __invoke(ChangeItemRequest $request, ItemRecord $itemId): Item|Refusal
    {
        $item = $this->items->change($itemId, $request->change());

        return $item instanceof Refusal ? $item : $this->resources->item($item, true, caller: Caller::of($request));
    }
}
