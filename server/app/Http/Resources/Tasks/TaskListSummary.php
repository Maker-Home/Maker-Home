<?php

declare(strict_types=1);

namespace App\Http\Resources\Tasks;

use App\Enums\Catalogue\TaskListKey;
use App\Support\Contract\Derived;
use App\Support\Tasks\TaskListInPath;
use App\Support\Tasks\TasksSummary;

/**
 * A task list as a worker's list gives it (docs/design.md QUE-1, QUE-3): its key, how many of its tasks the
 * caller is given now, and when the oldest of those began. The roles it is given to and where it posts are read by a manager with
 * readTaskList, and are not in a worker's list.
 */
final readonly class TaskListSummary
{
    /**
     * @param  TaskListKey  $key  Its key.
     * @param  int  $count  How many of its tasks the caller is given now: a task about a person the caller may not see is not counted. Derived.
     * @param  ?\DateTimeInterface  $oldestSince  When the fact of the oldest task the caller is given began. Null while the task list holds none for them. Derived.
     * @param  bool  $resolvable  Whether its tasks have no fact that changes, so a person resolves them (resolveTask) and each is a count of the repeats of one fault, with its title, count and newest occurrence. Every other task list's tasks leave when their fact changes.
     */
    public function __construct(
        public TaskListKey $key,
        #[Derived] public int $count,
        #[Derived] public ?\DateTimeInterface $oldestSince,
        public bool $resolvable,
    ) {}

    /**
     * The answer for a task list.
     *
     * @param  TaskListInPath  $taskList  The task list.
     * @param  TasksSummary  $summary  How many of its tasks the caller is given now, and the oldest.
     */
    public static function of(TaskListInPath $taskList, TasksSummary $summary): self
    {
        return new self($taskList->declaration->key, $summary->count, $summary->oldestSince, $taskList->declaration->resolvable);
    }
}
