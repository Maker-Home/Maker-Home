<?php

declare(strict_types=1);

namespace App\Services\Items;

use App\Contracts\PathRecordResource;
use App\Http\Controllers\Api\Items\ReadItem;
use App\Http\Resources\Items\Item as ItemResource;
use App\Models\Items\Item;
use App\Support\Api\Caller;
use App\Support\Api\ReadPermission;
use App\Support\Api\ResolvedPath;

/**
 * An item as its read gives it to the caller, built again under its row's lock, for the check of a write's
 * `If-Match` (docs/design.md API-26, PAY-67): the row locked `FOR UPDATE`, the lock every write of the item
 * takes, and what {@see ReadItem} answers, whole or as the public reads it. An item not offered is answered,
 * as its read answers it, only to a caller given items whole: anyone else drew no version of it and is asked
 * no tag, as is a caller without the permission the read declares ({@see ReadPermission}).
 */
final readonly class ItemRecordResource implements PathRecordResource
{
    /** The path parameter that names an item. */
    public const string PARAMETER = 'itemId';

    /**
     * @param  ItemResources  $resources  The read's answer, whole or not.
     * @param  ReadPermission  $reads  Whether the caller holds the permission the read declares.
     */
    public function __construct(
        private ItemResources $resources,
        private ReadPermission $reads,
    ) {}

    /**
     * Lock the item the path names, and answer it as its read would; nothing where the read would refuse.
     *
     * @param  ResolvedPath  $path  The path's records, the item among them.
     * @param  Caller  $caller  Who is calling.
     */
    #[\Override]
    public function lockAndGet(ResolvedPath $path, Caller $caller): ?ItemResource
    {
        $named = $path->records[self::PARAMETER] ?? null;
        if (! $named instanceof Item || ! $this->reads->isGrantedFor($caller, ReadItem::class, $named)) {
            return null;
        }
        $locked = Item::query()->whereKey($named->id)->lockForUpdate()->first();
        $whole = $this->resources->wholeFor($caller);
        if (! $locked instanceof Item || (! $whole && ! $locked->offered)) {
            return null;
        }

        return $this->resources->item($locked, $whole, caller: $caller);
    }
}
