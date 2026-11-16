<?php

declare(strict_types=1);

namespace App\Support\Queues;

/**
 * What a queue holds now for one caller, in brief (docs/design.md QUE-1, QUE-3, P6): how many of its items
 * the caller is given, and when the fact of the oldest of them began. Both are read from the queue's
 * reader when asked, and never kept.
 */
final readonly class QueueItemsSummary
{
    /**
     * @param  int  $count  How many items the caller is given.
     * @param  ?\DateTimeImmutable  $oldestSince  When the fact of the oldest of them began; null while there are none.
     */
    public function __construct(
        public int $count,
        public ?\DateTimeImmutable $oldestSince,
    ) {}
}
