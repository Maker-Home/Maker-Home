<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Items;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Items\ItemList;
use App\Services\Items\ItemAnswers;
use App\Services\Items\Items;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * List the extra items (docs/design.md SVC-1, SVC-2, SVC-3): the items offered now, the oldest
 * first, each with the terms it is offered on and their prices, who may take it, and for an item that
 * hands out numbered units how many it has and how many are free. Anyone may read it, so a member can see
 * what there is before taking one. A caller who may manage items is given every item, those not
 * offered included, with every term it is or was offered on and the tax class its lines are set apart in.
 */
final readonly class ListItems
{
    /**
     * @param  Items  $items  The items.
     * @param  ItemAnswers  $answers  The answer for each, and whether the caller is answered whole.
     */
    public function __construct(
        private Items $items,
        private ItemAnswers $answers,
    ) {}

    /**
     * One page of the items.
     *
     * @param  PagedListRequest  $request  The page.
     * @return ItemList|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request): ItemList|Refusal
    {
        $whole = $this->answers->wholeFor(Caller::of($request));
        $page = $this->items->page($request->page(), ! $whole);
        if ($page instanceof Refusal) {
            return $page;
        }

        return new ItemList($this->answers->items($page->items, $whole), $page->nextCursor);
    }
}
