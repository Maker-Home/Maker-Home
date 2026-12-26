<?php

declare(strict_types=1);

namespace App\Http\Resources\Tasks;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TaskListKey;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\Contract\ShownWith;
use App\Support\PublicId;
use App\Support\Tasks\TaskListInPath;
use App\Support\Tasks\TasksSummary;

/**
 * A task list as a worker's list gives it (QUE-1, QUE-3): its key, how many of its tasks the
 * caller is given now, when the oldest of those began, and whether it is the caller's own, given to a role they hold; and to a caller who may read the task lists' settings, the
 * roles it is given to and where it posts, as readTaskList gives them, so a page of every task list's settings reads
 * the list once.
 */
#[Example(['key' => 'guardianMissing', 'count' => 3, 'oldestSince' => '2030-04-28T15:00:00Z', 'resolvable' => false, 'yours' => false, 'roleIds' => ['Lt4wQ9zN']])]
final readonly class TaskListSummary
{
    /**
     * @param  TaskListKey  $key  Its key.
     * @param  int  $count  How many of its tasks the caller is given now: a task about a person the caller may not see is not counted. Derived.
     * @param  ?\DateTimeInterface  $oldestSince  When the fact of the oldest task the caller is given began. Null while the task list holds none for them. Derived.
     * @param  bool  $resolvable  Whether its tasks have no fact that changes, so a person resolves them (resolveTask) and each is a count of the repeats of one fault, with its title, count and newest occurrence. Every other task list's tasks leave when their fact changes.
     * @param  bool  $yours  Whether it is the caller's: given to a role they hold, so a role's home draws it. False for one a caller who may read the task lists' settings is given for its settings alone. Derived.
     * @param  ?list<PublicId>  $roleIds  The roles it is given to. Given only to a caller who may read the task lists' settings.
     * @param  ?TaskListPosting  $posting  Where it posts. Given only to a caller who may read the task lists' settings.
     */
    public function __construct(
        public TaskListKey $key,
        #[Derived] public int $count,
        #[Derived] public ?\DateTimeInterface $oldestSince,
        public bool $resolvable,
        #[Derived] public bool $yours,
        /** @var list<PublicId>|null The roles it is given to. Given only to a caller who may read the task lists' settings. */
        #[ShownWith(Permission::SystemTaskListView)] public ?array $roleIds = null,
        #[ShownWith(Permission::SystemTaskListView)] public ?TaskListPosting $posting = null,
    ) {}

    /**
     * The answer for a task list.
     *
     * @param  TaskListInPath  $taskList  The task list.
     * @param  TasksSummary  $summary  How many of its tasks the caller is given now, and the oldest.
     * @param  bool  $yours  Whether it is given to a role the caller holds.
     */
    public static function of(TaskListInPath $taskList, TasksSummary $summary, bool $yours): self
    {
        return new self($taskList->declaration->key, $summary->count, $summary->oldestSince, $taskList->declaration->resolvable, $yours, $taskList->roleIds, TaskListPosting::of($taskList->posting));
    }
}
