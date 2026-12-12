<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Items;

use App\Http\Resources\RecurringItems\ItemUnitHolding;
use App\Models\Items\ItemUnit;
use App\Services\Items\RecurringItemResources;
use App\Support\Api\Caller;
use Illuminate\Http\Request;

/**
 * Read a unit of an extra item with who holds it (docs/design.md SVC-12, SVC-14): the unit, with where it
 * stands today, the day it is to be cleared by where it is to be cleared, and its holder, and the holding that
 * holds it, which answers "whose unit is this?". The holding and the unit's holder are given only to a caller
 * who may read that holding, by a role that reads holdings or by a relationship to it, the one rule the list of
 * an item's units keeps, and are null for any other, as for a unit no holding holds; the visibility classes of
 * the people the holding names cut its fields on top (SEC-10, R129).
 */
final readonly class ReadItemUnit
{
    /**
     * @param  RecurringItemResources  $resources  The answer.
     */
    public function __construct(private RecurringItemResources $resources) {}

    /**
     * The unit and who holds it.
     *
     * @param  Request  $request  The call, which carries the caller.
     * @param  ItemUnit  $itemUnitId  The unit the path names.
     */
    public function __invoke(Request $request, ItemUnit $itemUnitId): ItemUnitHolding
    {
        return $this->resources->unit($itemUnitId, Caller::of($request));
    }
}
