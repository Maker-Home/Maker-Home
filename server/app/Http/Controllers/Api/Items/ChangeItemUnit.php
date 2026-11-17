<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Items;

use App\Http\Requests\Items\ChangeItemUnitRequest;
use App\Http\Resources\Items\ItemUnit;
use App\Models\Items\ItemUnit as ItemUnitRecord;
use App\Services\Items\ItemAnswers;
use App\Services\Items\ItemUnits;
use App\Support\Refusal;

/**
 * Change a unit of an extra item (docs/design.md SVC-1, SVC-12): its number, or where it is, as when
 * a tote is relabeled or moved. Who holds it does not change.
 */
final readonly class ChangeItemUnit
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
     * Change it.
     *
     * @param  ChangeItemUnitRequest  $request  What changes.
     * @param  ItemUnitRecord  $itemUnitId  The unit the path names.
     * @return ItemUnit|Refusal A refusal with code `unitNumberTaken` naming `number` for a number another
     *                          unit of the item not retired has.
     */
    public function __invoke(ChangeItemUnitRequest $request, ItemUnitRecord $itemUnitId): ItemUnit|Refusal
    {
        $unit = $this->units->change($itemUnitId, $request->number(), $request->location());

        return $unit instanceof Refusal ? $unit : $this->answers->unit($unit);
    }
}
