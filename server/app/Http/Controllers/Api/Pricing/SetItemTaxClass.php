<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Pricing;

use App\Http\Requests\Pricing\SetItemTaxClassRequest;
use App\Models\Items\Item;
use App\Services\Items\ItemRecordAnswer;
use App\Services\Items\Items;
use App\Support\Refusal;

/**
 * Set an extra item's lines apart in a tax class, or put them back in the class of their type of line
 * (docs/design.md PAY-66, PAY-67, PAY-72): its lines are taxed from then on as that class is. Setting it
 * apart in a taxed class takes the advice it was set apart on, which the item's row keeps, so its audit
 * entry carries it. A price already worked out keeps the taxes it was worked out with, and a line already
 * invoiced keeps the class it was priced in.
 *
 * Whether an item's lines are taxed is a decision of the tax table, so it is made under the tax table's
 * permission, `money.taxTable.manage`, with a standing reauthentication,
 * and never by the operations that make or change an item. It is made from the item as the caller read it
 * (API-26): the tag is asked of a caller the item's read gives it to, and covers the class for a caller it is
 * shown to ({@see ItemRecordAnswer}). It answers 204 with nothing of the item, to every caller alike, since
 * the tax table's permission does not give the item: a caller reads it again for its new tag.
 */
final readonly class SetItemTaxClass
{
    /**
     * @param  Items  $items  The items, which set an item apart through the tax table.
     */
    public function __construct(private Items $items) {}

    /**
     * Set it apart.
     *
     * @param  SetItemTaxClassRequest  $request  The class's key, or null, and the advice.
     * @param  Item  $itemId  The item the path names.
     * @return ?Refusal Null where it is set. A refusal: `unknownReference` naming `taxClassKey` for a key no
     *                  class has; `malformed` naming `advisedBy` for a taxed class with nobody's advice.
     */
    public function __invoke(SetItemTaxClassRequest $request, Item $itemId): ?Refusal
    {
        $item = $this->items->setTaxClass($itemId, $request->taxClassKey(), $request->advisedBy());

        return $item instanceof Refusal ? $item : null;
    }
}
