<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Queues;

use App\Http\Requests\Queues\ListQueueItemsRequest;
use App\Http\Resources\Queues\QueueItem;
use App\Http\Resources\Queues\QueueItemList;
use App\Services\Queues\NamesShown;
use App\Services\Queues\QueueItems;
use App\Support\Api\Caller;
use App\Support\Queues\QueueInPath;
use App\Support\Queues\QueueItemState;
use App\Support\Refusal;

/**
 * List the items of a queue (docs/design.md QUE-2, P6): each is there because of a fact, and leaves when
 * the fact changes; nobody ticks one off. The oldest first, a page at a time, only those taken or not
 * taken if asked, and only those the caller is given (R106).
 */
final readonly class ListQueueItems
{
    /**
     * @param  QueueItems  $items  The queue's items.
     * @param  NamesShown  $names  Which items the caller is given, and whose names they may see.
     */
    public function __construct(
        private QueueItems $items,
        private NamesShown $names,
    ) {}

    /**
     * One page of the items.
     *
     * @param  ListQueueItemsRequest  $request  The filter and the page.
     * @param  QueueInPath  $queueKey  The queue the path named.
     * @return QueueItemList|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(ListQueueItemsRequest $request, QueueInPath $queueKey): QueueItemList|Refusal
    {
        $caller = Caller::of($request);
        $page = $this->items->page($queueKey, $request->taken(), $request->page(), $this->names->itemsGiven($caller, $queueKey->declaration->key));
        if ($page instanceof Refusal) {
            return $page;
        }
        $shown = $this->names->for($caller);
        $factsShown = $this->names->factsFor($caller);

        return new QueueItemList(
            array_map(static fn (QueueItemState $state): QueueItem => QueueItem::of($queueKey->declaration->key, $state, $shown, $factsShown), $page->items),
            $page->nextCursor, $page->previousCursor, $page->totalSize, $page->totalSizeIsMore,
        );
    }
}
