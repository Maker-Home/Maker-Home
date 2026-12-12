<?php

declare(strict_types=1);

namespace App\Services\Items;

use App\Contracts\PathRecordResource;
use App\Http\Controllers\Api\RecurringItems\ReadRecurringItem;
use App\Http\Resources\RecurringItems\RecurringItem as RecurringItemResource;
use App\Models\Items\Item;
use App\Models\Items\RecurringItem;
use App\Support\Api\Caller;
use App\Support\Api\ReadPermission;
use App\Support\Api\ResolvedPath;

/**
 * A holding of an extra item as its read gives it to the caller, built again under its row's lock, for the
 * check of a write's `If-Match` (docs/design.md API-26, SVC-4): its item's row locked `FOR UPDATE` and then
 * its own, the order a renewal takes them in, and what {@see ReadRecurringItem} answers. A caller without
 * the permission the read declares for it ({@see ReadPermission}) drew no version, and is asked no tag.
 */
final readonly class RecurringItemRecordResource implements PathRecordResource
{
    /** The path parameter that names a holding. */
    public const string PARAMETER = 'recurringItemId';

    /**
     * @param  RecurringItemResources  $resources  The read's answer.
     * @param  ReadPermission  $reads  Whether the caller holds the permission the read declares.
     */
    public function __construct(
        private RecurringItemResources $resources,
        private ReadPermission $reads,
    ) {}

    /**
     * Lock the holding the path names, after its item, and answer it as its read would; nothing where the
     * read would refuse.
     *
     * @param  ResolvedPath  $path  The path's records, the holding among them.
     * @param  Caller  $caller  Who is calling.
     */
    #[\Override]
    public function lockAndGet(ResolvedPath $path, Caller $caller): ?RecurringItemResource
    {
        $named = $path->records[self::PARAMETER] ?? null;
        if (! $named instanceof RecurringItem || ! $this->reads->isGrantedFor($caller, ReadRecurringItem::class, $named)) {
            return null;
        }
        Item::query()->whereKey($named->item_id)->lockForUpdate()->first();
        $locked = RecurringItem::query()->whereKey($named->id)->lockForUpdate()->first();

        return $locked instanceof RecurringItem ? $this->resources->holding($locked, $caller) : null;
    }
}
