<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Queues;

use App\Http\Resources\Queues\Queue;
use App\Services\Queues\QueueItems;
use App\Services\Queues\QueueItemsGiven;
use App\Support\Api\Caller;
use App\Support\Queues\QueueInPath;
use Illuminate\Http\Request;

/**
 * Read one queue's settings (docs/design.md QUE-3, QUE-4): the roles it is given to and where it posts,
 * whoever it is given to, and how many of its items the caller is given.
 */
final readonly class ReadQueue
{
    /**
     * @param  QueueItems  $items  Counts its items.
     * @param  QueueItemsGiven  $shown  Which items the caller is given.
     */
    public function __construct(private QueueItems $items, private QueueItemsGiven $shown) {}

    /**
     * Read it.
     *
     * @param  Request  $request  The request, which carries the caller.
     * @param  QueueInPath  $queueKey  The queue the path named.
     */
    public function __invoke(Request $request, QueueInPath $queueKey): Queue
    {
        return Queue::of($queueKey, $this->items->summary($queueKey, $this->shown->itemsGiven(Caller::of($request), $queueKey->declaration->key)));
    }
}
