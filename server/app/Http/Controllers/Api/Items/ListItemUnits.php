<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Items;

use App\Http\Requests\Items\ListItemUnitsRequest;
use App\Http\Resources\Items\ItemUnitList;
use App\Models\Items\Item;
use App\Services\Items\ItemUnitsInclude;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * List the units of an extra item (docs/design.md SVC-1, SVC-12, SVC-14): every unit, retired ones included,
 * by where each is, then by number, then as they were added, each with its number, where it is, where it
 * stands today, the day it is to be cleared by where it is to be cleared, and who holds it, given only to a
 * caller who may read that holding. The units board and an item's page read it, kept to some states or to one
 * place.
 */
final readonly class ListItemUnits
{
    /**
     * @param  ItemUnitsInclude  $units  The pages of the units, as the item's include reads its first.
     */
    public function __construct(private ItemUnitsInclude $units) {}

    /**
     * One page of the units.
     *
     * @param  ListItemUnitsRequest  $request  The filters and the page.
     * @param  Item  $itemId  The item the path names.
     * @return ItemUnitList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(ListItemUnitsRequest $request, Item $itemId): ItemUnitList|Refusal
    {
        return $this->units->page($itemId, $request->page(), $request->filter(), Caller::of($request));
    }
}
