<?php

declare(strict_types=1);

namespace App\Http\Resources\Queues;

use App\Enums\Catalogue\QueueKey;
use App\Support\Queues\QueueInPath;

/**
 * A queue as a worker's list gives it (docs/design.md QUE-1, QUE-3): its key and how many of its items
 * the caller is given now. The roles it is given to and where it posts are read by a manager with
 * readQueue, and are not in a worker's list.
 */
final readonly class QueueSummary
{
    /**
     * @param  QueueKey  $key  Its key.
     * @param  int  $count  How many of its items the caller is given now: an item about a person the caller may not see is not counted.
     */
    public function __construct(
        public QueueKey $key,
        public int $count,
    ) {}

    /**
     * The answer for a queue.
     *
     * @param  QueueInPath  $queue  The queue.
     * @param  int  $count  How many of its items the caller is given now.
     */
    public static function of(QueueInPath $queue, int $count): self
    {
        return new self($queue->declaration->key, $count);
    }
}
