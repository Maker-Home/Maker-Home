<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Tasks;

use App\Http\Resources\Tasks\Task;
use App\Services\Permissions\PersonMentions;
use App\Services\Tasks\Tasks;
use App\Services\Tasks\VisibleTasks;
use App\Support\Api\Caller;
use App\Support\Tasks\TaskInPath;
use App\Support\Tasks\TaskListInPath;
use Illuminate\Http\Request;

/**
 * Unassign a task (docs/design.md QUE-2): a page of the task list sends it when a person presses
 * Unassign. Anyone who works the task list clears the assignee, whoever it is; a task assigned to nobody is
 * unassigned with nothing changed. The task answers as it now stands, with its new tag.
 */
final readonly class ClearTaskAssignee
{
    /**
     * @param  Tasks  $items  The task list's tasks.
     * @param  VisibleTasks  $given  Which tasks, and which facts that lead to where one is worked, the caller is given.
     * @param  PersonMentions  $mentions  Whose mentions the caller is given.
     */
    public function __construct(
        private Tasks $items,
        private VisibleTasks $given,
        private PersonMentions $mentions,
    ) {}

    /**
     * Unassign it.
     *
     * @param  Request  $request  The request, which carries the caller.
     * @param  TaskListInPath  $taskListKey  The task list the path named.
     * @param  TaskInPath  $taskId  The task the path named, in the task list now.
     */
    public function __invoke(Request $request, TaskListInPath $taskListKey, TaskInPath $taskId): Task
    {
        return Task::of($taskListKey->declaration->key, $this->items->unassign($taskId), $this->mentions->givenTo(Caller::of($request)), $this->given->getDetailsFor(Caller::of($request)));
    }
}
