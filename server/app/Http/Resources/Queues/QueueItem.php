<?php

declare(strict_types=1);

namespace App\Http\Resources\Queues;

use App\Enums\Catalogue\QueueKey;
use App\Http\Resources\Roles\PersonSummary;
use App\Models\People\Person;
use App\Support\PublicId;
use App\Support\Queues\QueueItemState;

/**
 * One item of a queue, as the API gives it (docs/design.md QUE-2): the record its fact is about, the
 * person where it is about one and the caller may see their name, since when the fact has held, who has
 * taken it, and its notes. Its id is the record's id within its queue.
 */
final readonly class QueueItem
{
    /**
     * @param  PublicId  $id  The item's id.
     * @param  QueueKey  $queueKey  Its queue.
     * @param  QueueItemRecord  $record  The record its fact is about.
     * @param  ?PersonSummary  $person  The person it is about; null when it is about none, or the caller may not see their name.
     * @param  \DateTimeInterface  $since  Since when the fact has held.
     * @param  ?PersonSummary  $takenBy  Who took it; null when nobody has, or the caller may not see their name.
     * @param  ?\DateTimeInterface  $takenAt  When it was taken; null when it is not taken.
     * @param  list<QueueItemNote>  $notes  Its notes, oldest first.
     */
    public function __construct(
        public PublicId $id,
        public QueueKey $queueKey,
        public QueueItemRecord $record,
        public ?PersonSummary $person,
        public \DateTimeInterface $since,
        public ?PersonSummary $takenBy,
        public ?\DateTimeInterface $takenAt,
        public array $notes,
    ) {}

    /**
     * The answer for an item.
     *
     * @param  QueueKey  $queueKey  Its queue.
     * @param  QueueItemState  $state  The item.
     * @param  \Closure(Person): bool  $nameShown  Whether the caller may see a person's name.
     */
    public static function of(QueueKey $queueKey, QueueItemState $state, \Closure $nameShown): self
    {
        $fact = $state->fact;
        $person = $fact->person !== null && $nameShown($fact->person) ? PersonSummary::of($fact->person) : null;
        $takenBy = $state->takenBy !== null && $nameShown($state->takenBy) ? PersonSummary::of($state->takenBy) : null;

        return new self(
            $fact->recordId,
            $queueKey,
            new QueueItemRecord($fact->kind, $fact->recordId),
            $person,
            $fact->since,
            $takenBy,
            $state->takenAt,
            array_map(QueueItemNote::of(...), $state->notes),
        );
    }
}
