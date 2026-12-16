<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\TaskLists;

use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /admin/task-lists/{taskListKey}/tasks/{taskId}/notes`: a task's notes (docs/design.md QUE-2), the
 * form's own page that the count of a row's notes and Add note open in the kit's modal: the notes, oldest
 * first, with who wrote each where the API names them, and under them the form that adds one
 * ({@see AddTaskNote}). The task is read from the page of the list it was shown on ({@see TaskOfPage}),
 * whose assignee, order and cursor its address carries; a task no longer on it is not found.
 */
final readonly class ShowTaskNotes
{
    /** The page's title. */
    public const string TITLE = 'Notes';

    /**
     * @param  TaskForm  $forms  The task list the path names.
     * @param  TaskOfPage  $items  The task.
     * @param  AdminResponses  $pages  The page for a refusal.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private TaskForm $forms,
        private TaskOfPage $items,
        private AdminResponses $pages,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the list's assignee, order and cursor in its query.
     * @param  string  $taskListKey  The task list's key, from the path.
     * @param  string  $taskId  The task's id, from the path.
     *
     * @throws NotFoundHttpException For a task the page of the list no longer holds.
     */
    public function __invoke(Request $request, string $taskListKey, string $taskId): Response
    {
        $taskList = $this->forms->taskList($taskListKey);
        $kept = TaskForm::kept($request->query->all());
        $item = $this->items->find($taskList, $taskId, $kept);
        if ($item instanceof Refusal) {
            return $this->pages->refusedPage($item, 'listTasks', self::TITLE);
        }
        if ($item === null) {
            throw new NotFoundHttpException;
        }

        return new Response($this->views->make('admin.taskLists.notes', [
            'taskList' => $taskList,
            'item' => $item,
            'kept' => $kept,
        ])->render());
    }
}
