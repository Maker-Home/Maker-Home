<?php

declare(strict_types=1);

namespace App\Support\Tasks;

use App\Models\People\Person;

/**
 * One task of a task list with what people left on it (docs/design.md QUE-2): its detail, who it is assigned to
 * while the assignment counts, and its notes, oldest first.
 */
final readonly class TaskState
{
    /**
     * @param  TaskDetails  $detail  Why it is in the task list.
     * @param  ?Person  $assignee  Who it is assigned to; null when nobody is, or the assignment no longer counts.
     * @param  ?\DateTimeImmutable  $assignedAt  Since when; null when it is not assigned.
     * @param  list<TaskNoteView>  $notes  Its notes, oldest first.
     */
    public function __construct(
        public TaskDetails $detail,
        public ?Person $assignee,
        public ?\DateTimeImmutable $assignedAt,
        public array $notes,
    ) {}
}
