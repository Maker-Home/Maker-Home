<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Items;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Items\ItemUnitList;
use App\Models\Items\Item;
use App\Services\Items\ItemAnswers;
use App\Services\Items\ItemUnits;
use App\Support\Refusal;

/**
 * List the units of an extra item (docs/design.md SVC-1, SVC-12): every unit, retired ones included,
 * the oldest first, each with its number, where it is and whether it is held. A unit is free while it is
 * neither held nor retired.
 */
final readonly class ListItemUnits
{
    /**
     * @param  ItemUnits  $units  The units.
     * @param  ItemAnswers  $answers  The answer for each.
     */
    public function __construct(
        private ItemUnits $units,
        private ItemAnswers $answers,
    ) {}

    /**
     * One page of the units.
     *
     * @param  PagedListRequest  $request  The page.
     * @param  Item  $itemId  The item the path names.
     * @return ItemUnitList|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request, Item $itemId): ItemUnitList|Refusal
    {
        $page = $this->units->page($itemId, $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new ItemUnitList($this->answers->units($itemId, $page->items), $page->nextCursor, $page->previousCursor, $page->totalSize, $page->totalSizeIsMore);
    }
}
