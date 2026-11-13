<?php

declare(strict_types=1);

namespace App\Support\Queues;

use App\Models\People\Person;

/**
 * One item of a queue with what people left on it (docs/design.md QUE-2): its fact, who has taken it
 * while the take counts, and its notes, oldest first.
 */
final readonly class QueueItemState
{
    /**
     * @param  QueueFact  $fact  Why it is in the queue.
     * @param  ?Person  $takenBy  Who took it; null when nobody has, or the take no longer counts.
     * @param  ?\DateTimeImmutable  $takenAt  When; null when it is not taken.
     * @param  list<QueueItemNoteView>  $notes  Its notes, oldest first.
     */
    public function __construct(
        public QueueFact $fact,
        public ?Person $takenBy,
        public ?\DateTimeImmutable $takenAt,
        public array $notes,
    ) {}
}
