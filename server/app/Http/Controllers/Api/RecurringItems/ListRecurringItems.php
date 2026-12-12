<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\RecurringItems;

use App\Http\Requests\RecurringItems\ListRecurringItemsRequest;
use App\Http\Resources\RecurringItems\RecurringItem;
use App\Services\Items\RecurringItemList;
use App\Services\Items\RecurringItemResources;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List the holdings of extra items (docs/design.md SVC-7, SVC-12, ADM-1): every holding, the oldest first,
 * by words in its holder's name, by the state it stands at today, by item, by a last paid day before a day, by
 * whether it is included and by who bills it, each with its holder and its unit. Words reach the holder's legal
 * name and email address only for a caller who may search those of everyone, as the list of people's do. A
 * holding whose holder the caller may not be given is left out (SEC-10). Every field of a holding is its
 * holder's account, so a filter is taken only from a caller who sees that class of everyone, as the list of
 * people refuses a filter on a field the caller may not see; the rows of a page are left out after it is read,
 * and its size would otherwise tell how many holdings the filter keeps that the caller is not given. A refusal
 * is counted as a security event. A holding's place in this list (readRecurringItemNeighbors) is read under
 * the same sight and refusals.
 */
final readonly class ListRecurringItems
{
    /**
     * @param  RecurringItemList  $list  The list as the caller is given it.
     * @param  RecurringItemResources  $resources  The answer for each.
     */
    public function __construct(
        private RecurringItemList $list,
        private RecurringItemResources $resources,
    ) {}

    /**
     * One page of the holdings.
     *
     * @param  ListRecurringItemsRequest  $request  The filters and the page.
     * @return Page<RecurringItem>|Refusal A refusal: `permissionMissing` for a filter from a caller who
     *                                     does not see every holder's account, or `secondFactorNeeded`
     *                                     where only their roles would let them and those powers are not
     *                                     live; `unknownReference` naming `itemId` for an item not on file;
     *                                     `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(ListRecurringItemsRequest $request): Page|Refusal
    {
        $page = $this->list->page($request->listFilters(), Caller::of($request), $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return $page->withItems($this->resources->holdings($page->items));
    }
}
