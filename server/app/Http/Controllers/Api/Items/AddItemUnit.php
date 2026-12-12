<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Items;

use App\Http\Requests\Items\AddItemUnitRequest;
use App\Http\Resources\Items\ItemUnit;
use App\Models\Items\Item;
use App\Services\Items\ItemResources;
use App\Services\Items\ItemUnits;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Add a numbered unit to an extra item (docs/design.md SVC-1): its number, its own within the item
 * among the units not retired, and where it is. It is free from then on.
 */
final readonly class AddItemUnit
{
    /**
     * @param  ItemUnits  $units  The units.
     * @param  ItemResources  $resources  The answer.
     */
    public function __construct(
        private ItemUnits $units,
        private ItemResources $resources,
    ) {}

    /**
     * Add it.
     *
     * @param  AddItemUnitRequest  $request  Its number and where it is.
     * @param  Item  $itemId  The item the path names.
     * @return ItemUnit|Refusal A refusal: `itemNotNumbered` for an item that hands out no numbered
     *                          units; `unitNumberTaken` naming `number` for a number another unit of the
     *                          item not retired has.
     */
    public function __invoke(AddItemUnitRequest $request, Item $itemId): ItemUnit|Refusal
    {
        $unit = $this->units->add($itemId, $request->number(), $request->location());

        return $unit instanceof Refusal ? $unit : $this->resources->unit($unit, Caller::of($request));
    }
}
