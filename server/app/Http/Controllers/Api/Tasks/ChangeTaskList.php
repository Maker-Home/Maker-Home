<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Tasks;

use App\Http\Requests\Tasks\ChangeTaskListRequest;
use App\Http\Resources\Tasks\TaskList;
use App\Services\Tasks\TaskListSettings;
use App\Services\Tasks\Tasks;
use App\Services\Tasks\VisibleTasks;
use App\Support\Api\Caller;
use App\Support\Refusal;
use App\Support\Tasks\TaskListInPath;

/**
 * Change a task list's settings (docs/design.md QUE-3, QUE-4, SLK-6, SLK-9, D155): the roles it is given to,
 * which changes who sees it, and whether it posts a daily summary or each new task to admin channels.
 * Only the task list's name and counts are posted, never anything personal.
 */
final readonly class ChangeTaskList
{
    /**
     * @param  TaskListSettings  $settings  What is set on the task list.
     * @param  Tasks  $items  Counts its tasks.
     * @param  VisibleTasks  $shown  Which tasks the caller is given.
     */
    public function __construct(
        private TaskListSettings $settings,
        private Tasks $items,
        private VisibleTasks $shown,
    ) {}

    /**
     * Change it.
     *
     * @param  ChangeTaskListRequest  $request  The roles and the posting.
     * @param  TaskListInPath  $taskListKey  The task list the path named.
     * @return TaskList|Refusal A refusal with code `unknownReference` for a role not in use, or a shared
     *                          place at no transport that posts to one.
     */
    public function __invoke(ChangeTaskListRequest $request, TaskListInPath $taskListKey): TaskList|Refusal
    {
        $roles = $request->roles();
        if ($roles instanceof Refusal) {
            return $roles;
        }
        $posting = $request->posting();
        if ($posting instanceof Refusal) {
            return $posting;
        }
        $changed = $this->settings->change($taskListKey, $roles, $posting);
        if ($changed instanceof Refusal) {
            return $changed;
        }

        return TaskList::of($changed, $this->items->summary($changed, $this->shown->itemsGiven(Caller::of($request), $changed->declaration->key)));
    }
}
