<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Items;

use App\Http\Requests\Items\ChangeItemUnitRequest;
use App\Http\Resources\RecurringItems\ItemUnitHolding;
use App\Models\Items\ItemUnit as ItemUnitRecord;
use App\Services\Items\ItemUnits;
use App\Services\Items\RecurringItemResources;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Change a unit of an extra item (docs/design.md SVC-1, SVC-12): its number, or where it is, as when
 * a tote is relabeled or moved. Who holds it does not change. The answer is the unit as its read gives it,
 * with its new tag (API-26).
 */
final readonly class ChangeItemUnit
{
    /**
     * @param  ItemUnits  $units  The units.
     * @param  RecurringItemResources  $resources  The answer, as the unit's read gives it.
     */
    public function __construct(
        private ItemUnits $units,
        private RecurringItemResources $resources,
    ) {}

    /**
     * Change it.
     *
     * @param  ChangeItemUnitRequest  $request  What changes.
     * @param  ItemUnitRecord  $itemUnitId  The unit the path names.
     * @return ItemUnitHolding|Refusal A refusal with code `unitNumberTaken` naming `number` for a number another
     *                                 unit of the item not retired has.
     */
    public function __invoke(ChangeItemUnitRequest $request, ItemUnitRecord $itemUnitId): ItemUnitHolding|Refusal
    {
        $unit = $this->units->change($itemUnitId, $request->number(), $request->location());

        return $unit instanceof Refusal ? $unit : $this->resources->unit($unit, Caller::of($request));
    }
}
