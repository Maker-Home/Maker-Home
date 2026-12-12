<?php

declare(strict_types=1);

namespace App\Services\Items;

use App\Contracts\PathRecordResource;
use App\Http\Controllers\Api\Items\ReadItemUnit;
use App\Http\Resources\RecurringItems\ItemUnitHolding;
use App\Models\Items\Item;
use App\Models\Items\ItemUnit;
use App\Support\Api\Caller;
use App\Support\Api\ReadPermission;
use App\Support\Api\ResolvedPath;

/**
 * A unit of an item as its read gives it to the caller, with the holding that holds it, built again under
 * its row's lock, for the check of a write's `If-Match` (docs/design.md API-26, SVC-12): its item's row
 * locked `FOR UPDATE` and then its own, the order a change of the unit and its release take them in, and
 * what {@see ReadItemUnit} answers. A caller without the permission the read declares ({@see ReadPermission})
 * drew no version, and is asked no tag.
 */
final readonly class ItemUnitRecordResource implements PathRecordResource
{
    /** The path parameter that names a unit. */
    public const string PARAMETER = 'itemUnitId';

    /**
     * @param  RecurringItemResources  $resources  The read's answer.
     * @param  ReadPermission  $reads  Whether the caller holds the permission the read declares.
     */
    public function __construct(
        private RecurringItemResources $resources,
        private ReadPermission $reads,
    ) {}

    /**
     * Lock the unit the path names, after its item, and answer it as its read would; nothing where the read
     * would refuse.
     *
     * @param  ResolvedPath  $path  The path's records, the unit among them.
     * @param  Caller  $caller  Who is calling.
     */
    #[\Override]
    public function lockAndGet(ResolvedPath $path, Caller $caller): ?ItemUnitHolding
    {
        $named = $path->records[self::PARAMETER] ?? null;
        if (! $named instanceof ItemUnit || ! $this->reads->isGrantedFor($caller, ReadItemUnit::class, $named)) {
            return null;
        }
        Item::query()->whereKey($named->item_id)->lockForUpdate()->first();
        $locked = ItemUnit::query()->whereKey($named->id)->lockForUpdate()->first();

        return $locked instanceof ItemUnit ? $this->resources->unit($locked, $caller) : null;
    }
}
