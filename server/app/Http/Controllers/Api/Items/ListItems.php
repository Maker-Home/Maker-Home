<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Items;

use App\Contracts\People\PersonRecords;
use App\Http\Requests\Items\ListItemsRequest;
use App\Http\Resources\Items\ItemList;
use App\Services\Items\ItemAnswers;
use App\Services\Items\Items;
use App\Support\Api\Caller;
use App\Support\Items\ItemBuyer;
use App\Support\Refusal;

/**
 * List the items of the Store (docs/design.md D307, POR-20, SVC-1, SVC-2, SVC-3): the items offered now,
 * the oldest first, each with its description, whether it is a donation, the prices it is offered at, who
 * may take it, and for an item that hands out numbered units how many it has and how many are free; only
 * the donations, or only the items that are no donation, where asked. Anyone may read it, so a person can
 * see what there is before taking one or giving. A caller who may manage items is given every item, those
 * not offered included, with every price it is or was offered at and the tax class its lines are set apart
 * in. Each price offered says what the checkout of a purchase at it will ask, for the person signed in, or
 * for a visitor where nobody is.
 */
final readonly class ListItems
{
    /**
     * @param  Items  $items  The items.
     * @param  ItemAnswers  $answers  The answer for each, and whether the caller is answered whole.
     * @param  PersonRecords  $people  The person signed in, whom each price's checkout is answered for.
     */
    public function __construct(
        private Items $items,
        private ItemAnswers $answers,
        private PersonRecords $people,
    ) {}

    /**
     * One page of the items.
     *
     * @param  ListItemsRequest  $request  The filter and the page.
     * @return ItemList|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(ListItemsRequest $request): ItemList|Refusal
    {
        $caller = Caller::of($request);
        $whole = $this->answers->wholeFor($caller);
        $page = $this->items->page($request->page(), ! $whole, $request->donation());
        if ($page instanceof Refusal) {
            return $page;
        }
        $signedIn = $caller->signedInPersonId();

        return new ItemList($this->answers->items($page->items, $whole, new ItemBuyer($signedIn === null ? null : $this->people->find($signedIn->value))), $page->nextCursor, $page->previousCursor, $page->totalSize, $page->totalSizeIsMore);
    }
}
