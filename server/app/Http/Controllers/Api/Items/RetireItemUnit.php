<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Items;

use App\Http\Resources\RecurringItems\ItemUnitHolding;
use App\Models\Items\ItemUnit as ItemUnitRecord;
use App\Services\Items\ItemUnits;
use App\Services\Items\RecurringItemResources;
use App\Support\Api\Caller;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Retire a unit of an extra item (docs/design.md SVC-1, SVC-12): it is never free again, and its
 * number may be given to another unit. It is kept, so a holding that named it still names it. A held unit
 * is not retired: its holding ends and it is found empty first. A unit retired already is answered as it
 * is. The answer is the unit as its read gives it, with its new tag (API-26).
 */
final readonly class RetireItemUnit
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
     * Retire it.
     *
     * @param  Request  $request  The request.
     * @param  ItemUnitRecord  $itemUnitId  The unit the path names.
     * @return ItemUnitHolding|Refusal A refusal with code `unitHeld` for a unit that is held.
     */
    public function __invoke(Request $request, ItemUnitRecord $itemUnitId): ItemUnitHolding|Refusal
    {
        $unit = $this->units->retire($itemUnitId);

        return $unit instanceof Refusal ? $unit : $this->resources->unit($unit, Caller::of($request));
    }
}
