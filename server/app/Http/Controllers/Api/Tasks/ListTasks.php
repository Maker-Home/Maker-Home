<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Tasks;

use App\Enums\Tasks\TaskSort;
use App\Http\Requests\Tasks\ListTasksRequest;
use App\Http\Resources\Tasks\Task;
use App\Http\Resources\Tasks\Tasks as TasksResource;
use App\Services\Permissions\PersonMentions;
use App\Services\Tasks\Tasks;
use App\Services\Tasks\VisibleTasks;
use App\Support\Api\Caller;
use App\Support\Refusal;
use App\Support\Tasks\TaskListInPath;
use App\Support\Tasks\TaskState;

/**
 * List the tasks of a task list (docs/design.md QUE-2, P6): each is there because of a fact, and leaves when
 * the fact changes, or, on the two task lists whose tasks have no such fact, when a person resolves it. The
 * oldest first, or the newest first where asked, a page at a time, only those assigned to one person or to
 * nobody if asked, and only those the caller is given (R106).
 */
final readonly class ListTasks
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
     * One page of the tasks.
     *
     * @param  ListTasksRequest  $request  The filter, the order and the page.
     * @param  TaskListInPath  $taskListKey  The task list the path named.
     * @return TasksResource|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(ListTasksRequest $request, TaskListInPath $taskListKey): TasksResource|Refusal
    {
        $caller = Caller::of($request);
        $page = $this->items->page($taskListKey, $request->assigneeId(), $request->sort() === TaskSort::SinceDescending, $request->page(), $this->given->itemsGiven($caller, $taskListKey->declaration->key));
        if ($page instanceof Refusal) {
            return $page;
        }
        $shown = $this->mentions->givenTo($caller);
        $detailsShown = $this->given->getDetailsFor($caller);

        return new TasksResource(
            array_map(static fn (TaskState $state): Task => Task::of($taskListKey->declaration->key, $state, $shown, $detailsShown), $page->items),
            $page->nextCursor, $page->previousCursor, $page->totalSize, $page->totalSizeIsMore,
        );
    }
}
