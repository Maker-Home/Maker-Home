<?php

declare(strict_types=1);

namespace App\Support\Queues;

use App\Models\People\Person;

/**
 * One item of a queue with what people left on it (docs/design.md QUE-2): its fact, who it is assigned to
 * while the assignment counts, and its notes, oldest first.
 */
final readonly class QueueItemState
{
    /**
     * @param  QueueFact  $fact  Why it is in the queue.
     * @param  ?Person  $assignee  Who it is assigned to; null when nobody is, or the assignment no longer counts.
     * @param  ?\DateTimeImmutable  $assignedAt  Since when; null when it is not assigned.
     * @param  list<QueueItemNoteView>  $notes  Its notes, oldest first.
     */
    public function __construct(
        public QueueFact $fact,
        public ?Person $assignee,
        public ?\DateTimeImmutable $assignedAt,
        public array $notes,
    ) {}
}
