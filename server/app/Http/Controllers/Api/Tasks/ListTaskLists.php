<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Tasks;

use App\Contracts\Authorizer;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Tasks\TaskListList;
use App\Http\Resources\Tasks\TaskListSummary;
use App\Services\Tasks\TaskListSettings;
use App\Services\Tasks\Tasks;
use App\Services\Tasks\VisibleTasks;
use App\Support\Api\Caller;
use App\Support\Api\CursorPager;
use App\Support\Refusal;
use App\Support\Tasks\TaskListInPath;

/**
 * List the caller's task lists, with a count on each and when its oldest task began (docs/design.md QUE-1,
 * QUE-3, D155, R106): the home of a role, which draws a card for each task list that holds something. A task list
 * is listed when the permission function says the caller reaches it, which it does through a role the task list
 * is given to; any other task list is left out, as though it did not exist. Each count, and the oldest, is of
 * the tasks the caller is given. Each row carries a task list's roles and where it posts only to a caller who may
 * read the task lists' settings, as readTaskList gives them. The task lists are in the catalogue's order, held
 * whole and paged by the shared pager; the catalogue holds fewer than a page of the default size, so one page holds them all.
 */
final readonly class ListTaskLists
{
    /**
     * @param  TaskListSettings  $settings  The task lists.
     * @param  Tasks  $items  Counts each task list's tasks and finds the oldest.
     * @param  Authorizer  $permissions  Says which task lists the caller reaches.
     * @param  VisibleTasks  $shown  Which tasks the caller is given.
     * @param  CursorPager  $pager  Pages the list.
     */
    public function __construct(
        private TaskListSettings $settings,
        private Tasks $items,
        private Authorizer $permissions,
        private VisibleTasks $shown,
        private CursorPager $pager,
    ) {}

    /**
     * One page of the task lists.
     *
     * @param  PagedListRequest  $request  The page.
     * @return TaskListList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request): TaskListList|Refusal
    {
        $caller = Caller::of($request);
        $taskLists = array_values(array_filter(
            $this->settings->all(),
            fn (TaskListInPath $taskList): bool => $this->permissions->checkRecord($caller, Permission::SystemTaskMineView, $taskList) === true,
        ));
        $sliced = $this->pager->slice($taskLists, $request->page(), static fn (TaskListInPath $taskList): string => $taskList->declaration->key->value, boundTo: 'taskLists');
        if ($sliced instanceof Refusal) {
            return $sliced;
        }

        return new TaskListList(
            array_map(fn (TaskListInPath $taskList): TaskListSummary => TaskListSummary::of($taskList, $this->items->summary($taskList, $this->shown->itemsGiven($caller, $taskList->declaration->key))), $sliced->items),
            $sliced->nextCursor,
            $sliced->previousCursor,
            $sliced->totalSize,
            $sliced->totalSizeIsMore,
        );
    }
}
