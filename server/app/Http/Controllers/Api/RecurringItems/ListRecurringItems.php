<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\RecurringItems;

use App\Enums\Catalogue\RefusalCode;
use App\Http\Requests\RecurringItems\ListRecurringItemsRequest;
use App\Http\Resources\RecurringItems\RecurringItemList;
use App\Services\Items\Items;
use App\Services\Items\RecurringItemAnswers;
use App\Services\Items\RecurringItemReader;
use App\Support\Items\RecurringItemFilter;
use App\Support\Refusal;

/**
 * List the holdings of extra items (docs/design.md SVC-7, SVC-12): every holding, the oldest first, by
 * the state it stands at today, by item and by a last paid day before a day, each with its holder and
 * its unit. A holding whose holder the caller may not be given is left out (SEC-10).
 */
final readonly class ListRecurringItems
{
    /**
     * @param  RecurringItemReader  $reader  The holdings.
     * @param  Items  $items  The item to keep to.
     * @param  RecurringItemAnswers  $answers  The answer for each.
     */
    public function __construct(
        private RecurringItemReader $reader,
        private Items $items,
        private RecurringItemAnswers $answers,
    ) {}

    /**
     * One page of the holdings.
     *
     * @param  ListRecurringItemsRequest  $request  The filters and the page.
     * @return RecurringItemList|Refusal A refusal: `unknownReference` naming `itemId` for an item not
     *                                   on file; `malformed` for a cursor this list did not give.
     */
    public function __invoke(ListRecurringItemsRequest $request): RecurringItemList|Refusal
    {
        $itemKey = null;
        if ($request->itemId() !== null) {
            $item = $this->items->find($request->itemId());
            if ($item === null) {
                return new Refusal(RefusalCode::UnknownReference, 'That service was not found.', 'itemId names no service.', ['itemId' => 'No such service.']);
            }
            $itemKey = $item->id;
        }
        $page = $this->reader->page(new RecurringItemFilter(itemKey: $itemKey, state: $request->state(), expiringBefore: $request->expiringBefore()), $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new RecurringItemList($this->answers->holdings($page->items), $page->nextCursor);
    }
}
