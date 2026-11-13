<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Queues;

use App\Http\Resources\Queues\Queue;
use App\Services\Queues\QueueItems;
use App\Support\Queues\QueueInPath;

/**
 * Read one queue's settings (docs/design.md QUE-3, QUE-4): the roles it is given to and where it posts,
 * whoever it is given to.
 */
final readonly class ReadQueue
{
    /**
     * @param  QueueItems  $items  Counts its items.
     */
    public function __construct(private QueueItems $items) {}

    /**
     * Read it.
     *
     * @param  QueueInPath  $queueKey  The queue the path named.
     */
    public function __invoke(QueueInPath $queueKey): Queue
    {
        return Queue::of($queueKey, $this->items->count($queueKey));
    }
}
