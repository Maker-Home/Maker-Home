<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Items;

use App\Http\Resources\Items\ItemUnit;
use App\Models\Items\ItemUnit as ItemUnitRecord;
use App\Services\Items\ItemAnswers;
use App\Services\Items\ItemUnits;
use App\Support\Refusal;

/**
 * Retire a unit of an extra item (docs/design.md SVC-1, SVC-12): it is never free again, and its
 * number may be given to another unit. It is kept, so a holding that named it still names it. A held unit
 * is not retired: its holding ends and it is found empty first. A unit retired already is answered as it
 * is.
 */
final readonly class RetireItemUnit
{
    /**
     * @param  ItemUnits  $units  The units.
     * @param  ItemAnswers  $answers  The answer.
     */
    public function __construct(
        private ItemUnits $units,
        private ItemAnswers $answers,
    ) {}

    /**
     * Retire it.
     *
     * @param  ItemUnitRecord  $itemUnitId  The unit the path names.
     * @return ItemUnit|Refusal A refusal with code `unitHeld` for a unit that is held.
     */
    public function __invoke(ItemUnitRecord $itemUnitId): ItemUnit|Refusal
    {
        $unit = $this->units->retire($itemUnitId);

        return $unit instanceof Refusal ? $unit : $this->answers->unit($unit);
    }
}
