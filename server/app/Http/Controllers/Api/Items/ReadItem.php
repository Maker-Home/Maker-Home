<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Items;

use App\Contracts\People\PersonRepository;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\Items\ReadItemRequest;
use App\Http\Resources\Items\Item;
use App\Models\Items\Item as ItemRecord;
use App\Services\Includes\IncludeReader;
use App\Services\Items\ItemResources;
use App\Services\Permissions\RecordPermissions;
use App\Support\Api\Caller;
use App\Support\Items\ItemBuyer;
use App\Support\Refusal;

/**
 * Read an extra item (docs/design.md SVC-1, SVC-2, SVC-3): the terms it is offered on and their
 * prices, who may take it, its grace, and for an item that hands out numbered units how many it has and
 * how many are free. Anyone may read an item that is offered now; any other caller is refused one that is
 * not, naming `members.item.edit`; an id that names no item is not found. A caller who may manage items reads
 * any item, with every term it is or was
 * offered on and the tax class its lines are set apart in. Each price offered says what the checkout of a
 * purchase at it will ask, for the person signed in, or for a visitor where nobody is.
 *
 * A caller names in `include` what to give beside it (API-25, R577, R579): its numbered units and the entries on
 * its waitlist, each the first page of its own list under the item, which goes on from the page's `nextCursor`.
 * The answer then carries `included`, `includable` and `includeWaiting`. An include the caller may not be given is
 * left out, and the call is never refused for it.
 */
final readonly class ReadItem
{
    /**
     * @param  ItemResources  $resources  The answer, and whether the caller is answered whole.
     * @param  PersonRepository  $people  The person signed in, whom each price's checkout is answered for.
     * @param  IncludeReader  $includes  Gives the includes named.
     */
    public function __construct(
        private ItemResources $resources,
        private PersonRepository $people,
        private IncludeReader $includes,
    ) {}

    /**
     * The item.
     *
     * @param  ReadItemRequest  $request  The includes named, and the caller.
     * @param  ItemRecord  $itemId  The item the path names.
     * @return Item|Refusal A refusal with code `permissionMissing` naming `members.item.edit` for an item not
     *                      offered, to a caller who may not manage items.
     */
    public function __invoke(ReadItemRequest $request, ItemRecord $itemId): Item|Refusal
    {
        $caller = Caller::of($request);
        $whole = $this->resources->wholeFor($caller);
        if (! $whole && ! $itemId->offered) {
            return RecordPermissions::notPermitted($request, Permission::MembersItemEdit);
        }
        $signedIn = $caller->signedInPersonId();

        $item = $this->resources->item($itemId, $whole, new ItemBuyer($signedIn === null ? null : $this->people->find($signedIn->value)), $caller);

        return $request->sentInclude() ? $item->withIncluded($this->includes->read($caller, $itemId, $itemId->publicId(), $request->includes())) : $item;
    }
}
