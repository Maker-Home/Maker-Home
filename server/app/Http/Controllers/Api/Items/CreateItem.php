<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Items;

use App\Http\Requests\Items\CreateItemRequest;
use App\Http\Resources\Items\Item;
use App\Services\Items\ItemResources;
use App\Services\Items\Items;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Make an extra item (docs/design.md SVC-1, SVC-3): its name, the terms it is offered on with the price
 * of each, whether it hands out numbered units, who may take it, and its grace. Its lines are in the tax
 * class of their type until the tax table sets the item apart (setItemTaxClass). An item that hands
 * out numbered units has none until they are added.
 */
final readonly class CreateItem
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
     * Make it.
     *
     * @param  CreateItemRequest  $request  The item's facts.
     * @return Item|Refusal A refusal with code `currencyRefused` naming `terms` for a price in another
     *                      currency than the organization's.
     */
    public function __invoke(CreateItemRequest $request): Item|Refusal
    {
        $item = $this->items->create($request->item());

        return $item instanceof Refusal ? $item : $this->resources->item($item, true, caller: Caller::of($request));
    }
}
