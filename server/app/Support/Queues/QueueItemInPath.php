<?php

declare(strict_types=1);

namespace App\Support\Queues;

use App\Contracts\Permissions\RoleReachedRecord;

/**
 * One item of a queue as a path names it (docs/design.md QUE-2): the queue and the item's fact as it
 * holds now. An item is reached through the roles its queue is given to, as its queue is.
 */
final readonly class QueueItemInPath implements RoleReachedRecord
{
    /**
     * @param  QueueInPath  $queue  The queue it is in.
     * @param  QueueFact  $fact  Why it is there.
     */
    public function __construct(
        public QueueInPath $queue,
        public QueueFact $fact,
    ) {}

    /**
     * The row keys of the roles its queue is given to.
     *
     * @return list<int>
     */
    #[\Override]
    public function roleKeys(): array
    {
        return $this->queue->roleKeys;
    }
}
