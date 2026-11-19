<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\RecurringItems;

use App\Http\Resources\RecurringItems\ItemUnitHolding;
use App\Models\Items\ItemUnit;
use App\Services\Items\RecurringItemAnswers;
use App\Support\Api\Caller;
use Illuminate\Http\Request;

/**
 * Read a unit of an extra item with who holds it (docs/design.md SVC-12): the unit, the holding that
 * holds it, and whether it is paid, which answers "whose tote is this?". The holding, which names its
 * holder, is given only to a caller who may see that holder's account, and is null for any other, as it is
 * for a unit no holding holds (SEC-10, R129).
 */
final readonly class ReadItemUnit
{
    /**
     * @param  RecurringItemAnswers  $answers  The answer.
     */
    public function __construct(private RecurringItemAnswers $answers) {}

    /**
     * The unit and who holds it.
     *
     * @param  Request  $request  The call, which carries the caller.
     * @param  ItemUnit  $itemUnitId  The unit the path names.
     */
    public function __invoke(Request $request, ItemUnit $itemUnitId): ItemUnitHolding
    {
        return $this->answers->unit($itemUnitId, Caller::of($request));
    }
}
