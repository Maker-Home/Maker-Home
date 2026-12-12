<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Pricing;

use App\Enums\Catalogue\Permission;
use App\Http\Requests\Pricing\SetItemTaxClassRequest;
use App\Http\Resources\Items\Item as ItemResource;
use App\Models\Items\Item;
use App\Services\Items\ItemRecordResource;
use App\Services\Items\ItemResources;
use App\Services\Items\Items;
use App\Services\Permissions\RecordPermissions;
use App\Support\Api\Caller;
use App\Support\Api\ResolvedPath;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Set an extra item's lines apart in a tax class, or put them back in the class of their type of line
 * (docs/design.md PAY-66, PAY-67, PAY-72): its lines are taxed from then on as that class is. Setting it
 * apart in a taxed class takes the advice it was set apart on, which the item's row keeps, so its audit
 * entry carries it. A price already worked out keeps the taxes it was worked out with, and a line already
 * invoiced keeps the class it was priced in.
 *
 * Whether an item's lines are taxed is a decision of the tax table, so it is made under the tax table's
 * permission, `money.taxClass.edit`, with a standing reauthentication,
 * and never by the operations that make or change an item. It is made from the item as the caller read it
 * (API-26), with the tag of that read, which covers the class for a caller it is shown to
 * ({@see ItemRecordResource}), and answers the item as reading it now gives it to the caller, with its new tag, so
 * a client saves again without reading. An item not offered, to a keeper of the tax table who may not manage
 * every item, is refused for that permission before anything is looked for (SEC-10), since a write takes only
 * what its caller is given.
 */
final readonly class SetItemTaxClass
{
    /**
     * @param  Items  $items  The items, which set an item apart through the tax table.
     * @param  ItemRecordResource  $reads  Whether reading the item gives it to the caller.
     * @param  ItemResources  $resources  The item as reading it gives it to the caller.
     */
    public function __construct(
        private Items $items,
        private ItemRecordResource $reads,
        private ItemResources $resources,
    ) {}

    /**
     * Set it apart.
     *
     * @param  SetItemTaxClassRequest  $request  The class's key, or null, and the advice.
     * @param  Item  $itemId  The item the path names.
     * @return ItemResource|Refusal The item as reading it gives it to the caller now. A refusal:
     *                              `permissionMissing` naming `members.item.edit` for an item not offered to a
     *                              caller who may not manage every item; `notFound` for one gone, or no longer
     *                              offered to such a caller, by the time it is locked; `unknownReference` naming `taxClassKey` for a key
     *                              no class has; `invalidArgument` naming `advisedBy` for a taxed class with nobody's
     *                              advice.
     */
    public function __invoke(SetItemTaxClassRequest $request, Item $itemId): ItemResource|Refusal
    {
        $caller = Caller::of($request);
        if (! $itemId->offered && ! $this->resources->wholeFor($caller)) {
            return RecordPermissions::notPermitted($request, Permission::MembersItemEdit);
        }
        if ($this->reads->lockAndGet(ResolvedPath::of($request), $caller) === null) {
            return StandardRefusals::notFound();
        }
        $item = $this->items->setTaxClass($itemId, $request->taxClassKey(), $request->advisedBy());

        return $item instanceof Refusal ? $item : $this->resources->item($itemId->refresh(), $this->resources->wholeFor($caller), caller: $caller);
    }
}
