<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Queues;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Queues\QueueList;
use App\Http\Resources\Queues\QueueSummary;
use App\Services\Queues\QueueItems;
use App\Services\Queues\QueueItemsGiven;
use App\Services\Queues\QueueSettings;
use App\Support\Api\Caller;
use App\Support\Api\CursorPager;
use App\Support\Queues\QueueInPath;
use App\Support\Refusal;

/**
 * List the caller's queues, with a count on each and when its oldest item began (docs/design.md QUE-1,
 * QUE-3, D155, R106): the home of a role, which draws a card for each queue that holds something. A queue
 * is listed when the permission function says the caller reaches it, which it does through a role the queue
 * is given to; any other queue is left out, as though it did not exist. Each count, and the oldest, is of
 * the items the caller is given. A worker's list carries neither a queue's roles nor where it posts, which
 * a manager reads with readQueue. The queues are in the catalogue's order, held whole and paged by the
 * shared pager.
 */
final readonly class ListQueues
{
    /**
     * @param  QueueSettings  $settings  The queues.
     * @param  QueueItems  $items  Counts each queue's items and finds the oldest.
     * @param  PermissionAnswer  $permissions  Says which queues the caller reaches.
     * @param  QueueItemsGiven  $shown  Which items the caller is given.
     * @param  CursorPager  $pager  Pages the list.
     */
    public function __construct(
        private QueueSettings $settings,
        private QueueItems $items,
        private PermissionAnswer $permissions,
        private QueueItemsGiven $shown,
        private CursorPager $pager,
    ) {}

    /**
     * One page of the queues.
     *
     * @param  PagedListRequest  $request  The page.
     * @return QueueList|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request): QueueList|Refusal
    {
        $caller = Caller::of($request);
        $queues = array_values(array_filter(
            $this->settings->all(),
            fn (QueueInPath $queue): bool => $this->permissions->forRecord($caller, Permission::SystemQueueItemMineView, $queue) === true,
        ));
        $sliced = $this->pager->slice($queues, $request->page(), static fn (QueueInPath $queue): string => $queue->declaration->key->value, boundTo: 'queues');
        if ($sliced instanceof Refusal) {
            return $sliced;
        }

        return new QueueList(
            array_map(fn (QueueInPath $queue): QueueSummary => QueueSummary::of($queue, $this->items->summary($queue, $this->shown->itemsGiven($caller, $queue->declaration->key))), $sliced->items),
            $sliced->nextCursor,
            $sliced->previousCursor,
            $sliced->totalSize,
            $sliced->totalSizeIsMore,
        );
    }
}
