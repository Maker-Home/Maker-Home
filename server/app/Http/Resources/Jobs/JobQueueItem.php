<?php

declare(strict_types=1);

namespace App\Http\Resources\Jobs;

use App\Enums\JobQueue\JobQueueItemState;
use App\Support\JobQueue\QueueItem;
use App\Support\PublicId;

/**
 * One item of the job queue, as the API gives it (docs/design.md section 5.5, LOG-2).
 */
final readonly class JobQueueItem
{
    /**
     * @param  PublicId  $id  The item's id.
     * @param  string  $type  What the work is, such as delivering a hook or sending a message.
     * @param  JobQueueItemState  $state  Where it stands.
     * @param  int  $attempts  The attempts it has had.
     * @param  ?\DateTimeInterface  $nextAttemptAt  When it is next tried, while it waits.
     * @param  ?string  $lastError  What it failed with for good.
     * @param  ?PublicId  $requestId  The request that led to this work (LOG-2).
     * @param  \DateTimeInterface  $createdAt  When it was first pushed.
     */
    public function __construct(
        public PublicId $id,
        public string $type,
        public JobQueueItemState $state,
        public int $attempts,
        public ?\DateTimeInterface $nextAttemptAt,
        public ?string $lastError,
        public ?PublicId $requestId,
        public \DateTimeInterface $createdAt,
    ) {}

    /**
     * The answer for an item.
     *
     * @param  QueueItem  $item  The item.
     *
     * @throws \LogicException When its id is not a public id, which the queue never writes.
     */
    public static function of(QueueItem $item): self
    {
        $id = PublicId::fromText($item->facts->id);
        if (! $id instanceof PublicId) {
            throw new \LogicException('A queue item carries a public id.');
        }
        $requestId = $item->facts->requestId === null ? null : PublicId::fromText($item->facts->requestId);

        return new self(
            $id,
            $item->facts->type,
            $item->state,
            max(0, $item->attempts),
            $item->nextAttemptAt,
            $item->lastError,
            $requestId instanceof PublicId ? $requestId : null,
            $item->createdAt,
        );
    }
}
