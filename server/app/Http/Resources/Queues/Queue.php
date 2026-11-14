<?php

declare(strict_types=1);

namespace App\Http\Resources\Queues;

use App\Enums\Catalogue\QueueKey;
use App\Support\PublicId;
use App\Support\Queues\QueueInPath;

/**
 * A queue, as a manager reads it (docs/design.md QUE-1, QUE-3, QUE-4): its key, how many of its items the
 * caller is given now, the roles it is given to and where it posts.
 */
final readonly class Queue
{
    /**
     * @param  QueueKey  $key  Its key.
     * @param  int  $count  How many of its items the caller is given now: an item about a person the caller may not see is not counted.
     * @param  list<PublicId>  $roleIds  The roles it is given to.
     * @param  QueuePosting  $posting  Where it posts.
     */
    public function __construct(
        public QueueKey $key,
        public int $count,
        public array $roleIds,
        public QueuePosting $posting,
    ) {}

    /**
     * The answer for a queue.
     *
     * @param  QueueInPath  $queue  The queue.
     * @param  int  $count  How many of its items the caller is given now.
     */
    public static function of(QueueInPath $queue, int $count): self
    {
        return new self($queue->declaration->key, $count, $queue->roleIds, QueuePosting::of($queue->posting));
    }
}
