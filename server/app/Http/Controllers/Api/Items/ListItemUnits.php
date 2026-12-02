<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Items;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Items\ItemUnitList;
use App\Models\Items\Item;
use App\Services\Items\ItemUnitsInclude;
use App\Support\Refusal;

/**
 * List the units of an extra item (docs/design.md SVC-1, SVC-12): every unit, retired ones included,
 * the oldest first, each with its number, where it is and whether it is held. A unit is free while it is
 * neither held nor retired.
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
     * @param  PagedListRequest  $request  The page.
     * @param  Item  $itemId  The item the path names.
     * @return ItemUnitList|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request, Item $itemId): ItemUnitList|Refusal
    {
        return $this->units->page($itemId, $request->page());
    }
}
