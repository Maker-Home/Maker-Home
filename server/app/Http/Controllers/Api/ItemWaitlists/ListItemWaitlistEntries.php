<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\ItemWaitlists;

use App\Http\Requests\ItemWaitlists\ListItemWaitlistEntriesRequest;
use App\Http\Resources\ItemWaitlists\ItemWaitlistEntryList;
use App\Models\Items\Item;
use App\Services\Items\ItemWaitlistAnswers;
use App\Services\Items\ItemWaitlistReader;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * List the entries on the waitlist of an extra item, for admins (docs/design.md SVC-10): the admin's
 * waitlist page of an item calls it. In line order, the first to join first, in one state or all, each
 * with its position, its offer and the offers it let run out. An entry whose person the caller may not see
 * is left out.
 */
final readonly class ListItemWaitlistEntries
{
    /**
     * @param  ItemWaitlistReader  $reader  The entries.
     * @param  ItemWaitlistAnswers  $answers  The answer for each.
     */
    public function __construct(
        private ItemWaitlistReader $reader,
        private ItemWaitlistAnswers $answers,
    ) {}

    /**
     * One page of the entries.
     *
     * @param  ListItemWaitlistEntriesRequest  $request  The state and the page.
     * @param  Item  $itemId  The item the path named.
     * @return ItemWaitlistEntryList|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(ListItemWaitlistEntriesRequest $request, Item $itemId): ItemWaitlistEntryList|Refusal
    {
        $page = $this->reader->page($itemId, null, $request->state(), $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new ItemWaitlistEntryList($this->answers->of($page->items, Caller::of($request)), $page->nextCursor);
    }
}
