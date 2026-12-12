<?php

declare(strict_types=1);

namespace App\Services\Items;

use App\Contracts\PathRecordResource;
use App\Http\Controllers\Api\ItemWaitlists\ReadItemWaitlistEntry;
use App\Http\Resources\ItemWaitlists\ItemWaitlistEntry as ItemWaitlistEntryResource;
use App\Models\Items\Item;
use App\Models\Items\ItemWaitlistEntry;
use App\Support\Api\Caller;
use App\Support\Api\ReadPermission;
use App\Support\Api\ResolvedPath;

/**
 * A place on an item's waiting list as its read gives it to the caller, built again under its row's lock,
 * for the check of a write's `If-Match` (docs/design.md API-26, SVC-10): its item's row locked
 * `FOR UPDATE` and then its own, the order leaving the list takes them in, and what
 * {@see ReadItemWaitlistEntry} answers. A caller without the permission the read declares for it
 * ({@see ReadPermission}) drew no version, and is asked no tag.
 */
final readonly class ItemWaitlistEntryRecordResource implements PathRecordResource
{
    /** The path parameter that names a place on a waiting list. */
    public const string PARAMETER = 'itemWaitlistEntryId';

    /**
     * @param  ItemWaitlistResources  $resources  The read's answer.
     * @param  ReadPermission  $reads  Whether the caller holds the permission the read declares.
     */
    public function __construct(
        private ItemWaitlistResources $resources,
        private ReadPermission $reads,
    ) {}

    /**
     * Lock the place the path names, after its item, and answer it as its read would; nothing where the
     * read would refuse.
     *
     * @param  ResolvedPath  $path  The path's records, the place among them.
     * @param  Caller  $caller  Who is calling.
     */
    #[\Override]
    public function lockAndGet(ResolvedPath $path, Caller $caller): ?ItemWaitlistEntryResource
    {
        $named = $path->records[self::PARAMETER] ?? null;
        if (! $named instanceof ItemWaitlistEntry || ! $this->reads->isGrantedFor($caller, ReadItemWaitlistEntry::class, $named)) {
            return null;
        }
        Item::query()->whereKey($named->item_id)->lockForUpdate()->first();
        $locked = ItemWaitlistEntry::query()->whereKey($named->id)->lockForUpdate()->first();

        return $locked instanceof ItemWaitlistEntry ? $this->resources->one($locked, $caller) : null;
    }
}
