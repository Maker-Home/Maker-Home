<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Items;

use App\Http\Requests\Items\ReadItemUnitNeighborsRequest;
use App\Http\Resources\Lists\ListNeighbor;
use App\Http\Resources\Lists\ListNeighbors;
use App\Models\Items\Item;
use App\Models\Items\ItemUnit;
use App\Services\Items\ItemUnits;
use App\Services\Permissions\RecordPermissions;
use App\Support\Refusal;

/**
 * Read where a unit stands in the list of its item's units (docs/design.md ADM-1, SVC-12): the units before and
 * after it in the list's own order, by where each is, then by number, retired ones included, its place and the
 * total, so that a unit's page can step through its item's units. It stands under the list's own path, beside
 * it, and takes the list's filters.
 *
 * It is read as the list is, under its permission, from the one query both call ({@see ItemUnits::neighbors()}).
 * A unit of another item is refused as an id that names nothing is. Each neighbor is named by its number, as the
 * list's row gives it. The list is worked out afresh and nothing is kept.
 */
final readonly class ReadItemUnitNeighbors
{
    /**
     * @param  ItemUnits  $units  The list.
     * @param  RecordPermissions  $records  Refuses a unit of another item as one that does not exist.
     */
    public function __construct(
        private ItemUnits $units,
        private RecordPermissions $records,
    ) {}

    /**
     * The unit's place.
     *
     * @param  ReadItemUnitNeighborsRequest  $request  The list's filters.
     * @param  Item  $itemId  The item the path names, whose list it is.
     * @param  ItemUnit  $itemUnitId  The unit the path names.
     * @return ListNeighbors|Refusal A refusal for a unit of another item, as for an id of none.
     */
    public function __invoke(ReadItemUnitNeighborsRequest $request, Item $itemId, ItemUnit $itemUnitId): ListNeighbors|Refusal
    {
        if ($itemUnitId->item_id !== $itemId->id) {
            return $this->records->asMissing($request, 'itemUnitId');
        }
        $neighbors = $this->units->neighbors($itemId, $itemUnitId, $request->filter());

        return ListNeighbors::of($neighbors->map(static fn (ItemUnit $unit): ListNeighbor => new ListNeighbor($unit->publicId(), $unit->number)));
    }
}
