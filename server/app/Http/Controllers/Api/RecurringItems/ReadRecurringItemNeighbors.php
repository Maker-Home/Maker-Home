<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\RecurringItems;

use App\Http\Requests\RecurringItems\ReadRecurringItemNeighborsRequest;
use App\Http\Resources\Lists\ListNeighbor;
use App\Http\Resources\Lists\ListNeighbors;
use App\Models\Items\RecurringItem;
use App\Services\Items\RecurringItemList;
use App\Services\Items\RecurringItemReader;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Read where a holding stands in the list of holdings (docs/design.md ADM-1, SVC-7, SVC-12): the holdings before
 * and after it under the list's own filters, the oldest first, its place and the total, so that a holding's page
 * can step through the list it was opened from, the people who hold one item among them. Each neighbor is named
 * by its holder's name, as the list's row names it. The list is worked out afresh and nothing is kept.
 *
 * It is read as the list is, under the list's permission, from the one query both call
 * ({@see RecurringItemList::neighbors()}), and only to a caller who sees the account and the name of every
 * holder, since its place and its total would otherwise tell what the list's rows leave out; any other caller
 * is refused in the list's words and counted as the list counts it. A holding whose holder the caller may not be
 * given is refused before anything of the list is read, as an id that names nothing is (R129). A holding the
 * filters do not keep holds its place.
 */
final readonly class ReadRecurringItemNeighbors
{
    /**
     * @param  RecurringItemList  $list  The list as the caller is given it.
     * @param  RecurringItemReader  $reader  Each neighbor's holder.
     */
    public function __construct(
        private RecurringItemList $list,
        private RecurringItemReader $reader,
    ) {}

    /**
     * The holding's place.
     *
     * @param  ReadRecurringItemNeighborsRequest  $request  The list's filters.
     * @param  RecurringItem  $recurringItemId  The holding the path named.
     * @return ListNeighbors|Refusal A refusal: `permissionMissing` for a caller who does not see the account and
     *                               the name of every holder, or `secondFactorNeeded` where only their roles
     *                               would let them and those powers are not live; `unknownReference` naming
     *                               `itemId` for an item not on file.
     */
    public function __invoke(ReadRecurringItemNeighborsRequest $request, RecurringItem $recurringItemId): ListNeighbors|Refusal
    {
        $neighbors = $this->list->neighbors($request->listFilters(), Caller::of($request), $recurringItemId);
        if ($neighbors instanceof Refusal) {
            return $neighbors;
        }

        return ListNeighbors::of($neighbors->map(fn (RecurringItem $holding): ListNeighbor => new ListNeighbor($holding->publicId(), $this->reader->view($holding)->holder->display_name)));
    }
}
