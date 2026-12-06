<?php

declare(strict_types=1);

namespace App\Http\Resources\Queues;

use App\Enums\Catalogue\QueueKey;
use App\Support\Contract\Derived;
use App\Support\PublicId;
use App\Support\Queues\QueueInPath;
use App\Support\Queues\QueueItemsSummary;

/**
 * A queue, as a manager reads it (docs/design.md QUE-1, QUE-3, QUE-4): its key, how many of its items the
 * caller is given now and when the oldest of those began, the roles it is given to and where it posts.
 */
final readonly class Queue
{
    /**
     * @param  QueueKey  $key  Its key.
     * @param  int  $count  How many of its items the caller is given now: an item about a person the caller may not see is not counted. Derived.
     * @param  ?\DateTimeInterface  $oldestSince  When the fact of the oldest item the caller is given began. Null while the queue holds none for them. Derived.
     * @param  bool  $resolvable  Whether its items have no fact that changes, so a person resolves them (resolveQueueItem) and each is a count of the repeats of one fault, with its title, count and newest occurrence. Every other queue's items leave when their fact changes.
     * @param  list<PublicId>  $roleIds  The roles it is given to.
     * @param  QueuePosting  $posting  Where it posts.
     */
    public function __construct(
        public QueueKey $key,
        #[Derived] public int $count,
        #[Derived] public ?\DateTimeInterface $oldestSince,
        public bool $resolvable,
        public array $roleIds,
        public QueuePosting $posting,
    ) {}

    /**
     * The answer for a queue.
     *
     * @param  QueueInPath  $queue  The queue.
     * @param  QueueItemsSummary  $summary  How many of its items the caller is given now, and the oldest.
     */
    public static function of(QueueInPath $queue, QueueItemsSummary $summary): self
    {
        return new self($queue->declaration->key, $summary->count, $summary->oldestSince, $queue->declaration->resolvable, $queue->roleIds, QueuePosting::of($queue->posting));
    }
}
