<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Tasks;

use App\Http\Resources\Tasks\TaskList;
use App\Services\Tasks\Tasks;
use App\Services\Tasks\VisibleTasks;
use App\Support\Api\Caller;
use App\Support\Tasks\TaskListInPath;
use Illuminate\Http\Request;

/**
 * Read one task list's settings (docs/design.md QUE-3, QUE-4): the roles it is given to and where it posts,
 * whoever it is given to, and how many of its tasks the caller is given.
 */
final readonly class ReadTaskList
{
    /**
     * @param  Tasks  $items  Counts its tasks.
     * @param  VisibleTasks  $shown  Which tasks the caller is given.
     */
    public function __construct(private Tasks $items, private VisibleTasks $shown) {}

    /**
     * Read it.
     *
     * @param  Request  $request  The request, which carries the caller.
     * @param  TaskListInPath  $taskListKey  The task list the path named.
     */
    public function __invoke(Request $request, TaskListInPath $taskListKey): TaskList
    {
        return TaskList::of($taskListKey, $this->items->summary($taskListKey, $this->shown->itemsGiven(Caller::of($request), $taskListKey->declaration->key)));
    }
}
