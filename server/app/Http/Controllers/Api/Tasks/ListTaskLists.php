<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Tasks;

use App\Contracts\Authorizer;
use App\Contracts\Permissions\RecordAuthorization;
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
 * List the caller's task lists, with a count on each and when its oldest task began (QUE-1, QUE-3).
 *
 * A task list is listed when the caller reaches it through a role it is given to, or where the caller may
 * read the task lists' settings (`system.taskList.view`, asked without stamping a role's use), so an admin
 * with that permission is given every task list; any other task list is left out, as though it did not
 * exist. Each count, and the oldest, is of the tasks the caller is given (QUE-2), and each row says whether
 * the task list is the caller's own (`yours`). A row carries the task list's roles and where it posts only
 * to a caller who may read the task lists' settings, as readTaskList gives them. The task lists are in the
 * catalogue's order; the catalogue holds fewer than a page of the default size, so one page holds them all.
 */
final readonly class ListTaskLists
{
    /**
     * @param  TaskListSettings  $settings  The task lists.
     * @param  Tasks  $items  Counts each task list's tasks and finds the oldest.
     * @param  Authorizer  $permissions  Says which task lists the caller reaches through a role they are given to.
     * @param  RecordAuthorization  $settingsReaders  Whether the caller may read a task list's settings, asked without stamping a role's use.
     * @param  VisibleTasks  $shown  Which tasks the caller is given.
     * @param  CursorPager  $pager  Pages the list.
     */
    public function __construct(
        private TaskListSettings $settings,
        private Tasks $items,
        private Authorizer $permissions,
        private RecordAuthorization $settingsReaders,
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
        $yours = [];
        $taskLists = [];
        foreach ($this->settings->all() as $taskList) {
            $works = $this->permissions->checkRecord($caller, Permission::SystemTaskMineView, $taskList) === true;
            if ($works || $this->settingsReaders->checkRecordUnstamped($caller, Permission::SystemTaskListView, $taskList) === true) {
                $taskLists[] = $taskList;
                $yours[$taskList->declaration->key->value] = $works;
            }
        }
        $sliced = $this->pager->slice($taskLists, $request->page(), static fn (TaskListInPath $taskList): string => $taskList->declaration->key->value, boundTo: 'taskLists');
        if ($sliced instanceof Refusal) {
            return $sliced;
        }

        return new TaskListList(
            array_map(fn (TaskListInPath $taskList): TaskListSummary => TaskListSummary::of($taskList, $this->items->summary($taskList, $this->shown->itemsGiven($caller, $taskList->declaration->key)), $yours[$taskList->declaration->key->value] ?? false), $sliced->items),
            $sliced->nextCursor,
            $sliced->previousCursor,
            $sliced->totalSize,
            $sliced->totalSizeIsMore,
        );
    }
}
