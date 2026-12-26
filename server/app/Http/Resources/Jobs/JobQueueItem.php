<?php

declare(strict_types=1);

namespace App\Http\Resources\Jobs;

use App\Enums\JobQueue\JobQueueItemState;
use App\Support\Contract\Example;
use App\Support\JobQueue\QueueItem;
use App\Support\PublicId;

/**
 * One item of the job queue, as the API gives it (LOG-2).
 */
#[Example(['id' => 'Bs5kD8tL', 'type' => 'deliverHook', 'state' => 'waiting', 'attempts' => 0, 'nextAttemptAt' => '2030-05-04T18:31:00Z', 'lastError' => null, 'requestId' => 'Kq7m8sHd', 'createdAt' => '2030-01-15T14:05:00Z'])]
final readonly class JobQueueItem
{
    /**
     * @param  PublicId  $id  The item's id.
     * @param  string  $type  What the work is, such as delivering a hook or sending a message.
     * @param  JobQueueItemState  $state  Where it stands.
     * @param  int  $attempts  The attempts it has had.
     * @param  ?\DateTimeInterface  $nextAttemptAt  When it is next tried, while it waits; null otherwise.
     * @param  ?string  $lastError  What it failed with for good; null while it has not.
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
        $id = PublicId::fromText($item->details->id);
        if (! $id instanceof PublicId) {
            throw new \LogicException('A task carries a public id.');
        }
        $requestId = $item->details->requestId === null ? null : PublicId::fromText($item->details->requestId);

        return new self(
            $id,
            $item->details->type,
            $item->state,
            max(0, $item->attempts),
            $item->nextAttemptAt,
            $item->lastError,
            $requestId instanceof PublicId ? $requestId : null,
            $item->createdAt,
        );
    }
}
