<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\TaskLists;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\Task;
use App\ApiClient\TaskListKey;
use App\ApiClient\TaskSort;
use App\Support\Admin\Lists\ListDeclaration;

/**
 * One task of a task list as the page of its list that it was shown on gives it (docs/design.md QUE-2,
 * listTasks): a task has no read of one, so a page opened from a row, its notes or Assign to…, is
 * given the list's assignee, order and cursor and asks for that page again, one call, and finds the task on
 * it. A task no longer on that page is not found.
 */
final readonly class TaskOfPage
{
    /**
     * @param  ApiClient  $api  The API.
     */
    public function __construct(private ApiClient $api) {}

    /**
     * The task.
     *
     * @param  TaskListKey  $taskList  Its task list.
     * @param  string  $itemId  Its id.
     * @param  array<string, string>  $kept  The list's assignee, order and cursor it was shown with ({@see TaskForm::kept()}).
     * @return Task|Refusal|null The task; the API's refusal of the list; null where the page no longer holds it.
     */
    public function find(TaskListKey $taskList, string $itemId, array $kept): Task|Refusal|null
    {
        $page = $this->api->listTasks(
            $taskList,
            $kept[TasksList::ASSIGNEE] ?? null,
            TaskSort::tryFrom($kept[ListDeclaration::SORT] ?? ''),
            $kept[ListDeclaration::CURSOR] ?? null,
        );
        if ($page instanceof Refusal) {
            return $page;
        }
        foreach ($page->items as $item) {
            if ($item->id === $itemId) {
                return $item;
            }
        }

        return null;
    }
}
