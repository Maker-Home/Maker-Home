<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Items;

use App\Enums\Catalogue\Permission;
use App\Http\Requests\Items\ReadItemNeighborsRequest;
use App\Http\Resources\Lists\ListNeighbor;
use App\Http\Resources\Lists\ListNeighbors;
use App\Models\Items\Item;
use App\Services\Items\ItemResources;
use App\Services\Items\Items;
use App\Services\Items\ListedItems;
use App\Services\Permissions\RecordPermissions;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Read where an item stands in the list of the Store (docs/design.md ADM-1, SVC-1, SVC-13, EVT-45): the items
 * before and after it under the list's own filters, the oldest first, or in the order a course or an event lists
 * them where the list is kept to one, its place and the total, so that an item's page can step through the list.
 * Each neighbor is named by its name, as the list's row names it. The list is worked out afresh and nothing is
 * kept.
 *
 * It is read as the list is, under the list's permission, from the one query both call
 * ({@see Items::neighbors()}), or the items a course or an event lists kept as the list keeps them
 * ({@see Items::listedNeighbors()}), with the one sight both ask ({@see ItemResources::wholeFor()}): a caller who may
 * manage items steps through every item, and any other through the items offered now that the Store shows
 * alone. The item the path names is refused as reading it refuses it, an item not offered to a caller who may
 * not manage items, before anything of the list is read. One the list does not keep now holds its place in the
 * Store's list, and has none among the items a course or an event lists.
 */
final readonly class ReadItemNeighbors
{
    /**
     * @param  Items  $items  The list.
     * @param  ItemResources  $resources  Whether the caller is given every item.
     * @param  ListedItems  $listed  The items a course or an event lists.
     */
    public function __construct(
        private Items $items,
        private ItemResources $resources,
        private ListedItems $listed,
    ) {}

    /**
     * The item's place.
     *
     * @param  ReadItemNeighborsRequest  $request  The list's filters.
     * @param  Item  $itemId  The item the path named.
     * @return ListNeighbors|Refusal A refusal with code `permissionMissing` naming `members.item.edit` for an
     *                               item not offered, to a caller who may not manage items.
     */
    public function __invoke(ReadItemNeighborsRequest $request, Item $itemId): ListNeighbors|Refusal
    {
        $whole = $this->resources->wholeFor(Caller::of($request));
        if (! $whole && ! $itemId->offered) {
            return RecordPermissions::notPermitted($request, Permission::MembersItemEdit);
        }
        $courseId = $request->courseId();
        $eventId = $request->eventId();
        $neighbors = match (true) {
            $courseId !== null => $this->items->listedNeighbors($this->listed->ofCourseId($courseId), $itemId, ! $whole, $request->donation()),
            $eventId !== null => $this->items->listedNeighbors($this->listed->ofEventId($eventId), $itemId, ! $whole, $request->donation()),
            default => $this->items->neighbors($itemId, ! $whole, $request->donation()),
        };

        return ListNeighbors::of($neighbors->map(static fn (Item $neighbor): ListNeighbor => new ListNeighbor($neighbor->publicId(), $neighbor->name)));
    }
}
