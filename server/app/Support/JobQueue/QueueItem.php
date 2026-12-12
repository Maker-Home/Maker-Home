<?php

declare(strict_types=1);

namespace App\Support\JobQueue;

use App\Enums\JobQueue\JobQueueItemState;

/**
 * One item of the job queue as read from Laravel's tables: a row of `jobs`, waiting or taken by a worker,
 * or a row of `failed_jobs`.
 */
final readonly class QueueItem
{
    /**
     * @param  QueuedJobDetails  $details  The facts the queue keeps in its payload.
     * @param  JobQueueItemState  $state  Where it stands.
     * @param  int  $attempts  The attempts it has had.
     * @param  ?\DateTimeImmutable  $nextAttemptAt  When it is next tried, while it waits.
     * @param  ?string  $lastError  The error it failed with for good, its first line.
     * @param  \DateTimeImmutable  $createdAt  When it was first pushed.
     * @param  ?string  $failedUuid  Laravel's id of its failed row, while it has one.
     */
    public function __construct(
        public QueuedJobDetails $details,
        public JobQueueItemState $state,
        public int $attempts,
        public ?\DateTimeImmutable $nextAttemptAt,
        public ?string $lastError,
        public \DateTimeImmutable $createdAt,
        public ?string $failedUuid,
    ) {}
}
