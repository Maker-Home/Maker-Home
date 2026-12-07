<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\TaskLists;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /admin/taskLists/{taskListKey}/tasks/{taskId}/assignee`: Assign to…, from a row's More (docs/design.md
 * QUE-2): the kit's search of the roll by the words of a name or an email address (listPeople), ten at a time
 * by its own cursor, only once something is typed. Each person found has Assign, a form that assigns the task
 * to them with the task's version tag ({@see SetTaskAssignee}) and goes back to the task list's page; a person
 * who does not work the task list is refused there, in the API's words, in the task's row. The task is read from
 * the page of the list it was shown on ({@see TaskOfPage}). Each search is a page of its own: its box is a
 * GET form, which works with script off.
 */
final readonly class FindTaskAssignee
{
    /** The page's title. */
    public const string TITLE = 'Assign to';

    /** The query's name of the words searched for. */
    public const string FIND = 'find';

    /** The query's name of the search's cursor. */
    public const string FOUND_CURSOR = 'foundCursor';

    /** How many people a page of the search shows. */
    private const int FEW = 10;

    /**
     * @param  TaskForm  $forms  The task list the path names.
     * @param  TaskOfPage  $items  The task.
     * @param  ApiPool  $pool  The request's reads.
     * @param  AdminAnswers  $pages  The page for a refusal.
     * @param  RefusalsForPeople  $refusals  A refused search as the page shows it.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private TaskForm $forms,
        private TaskOfPage $items,
        private ApiPool $pool,
        private AdminAnswers $pages,
        private RefusalsForPeople $refusals,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the list's assignee, order and cursor, the words and the search's cursor in its query.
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
        $find = FormInput::query($request, self::FIND);
        $found = $find === null ? null : $this->pool->listPeople($find, cursor: FormInput::query($request, self::FOUND_CURSOR), limit: self::FEW, returnTotalSize: true)->answer();
        $refusal = $found instanceof Refusal ? $this->refusals->forPerson($found, 'listPeople') : null;

        return new Response($this->views->make('admin.taskLists.findAssignee', [
            'taskList' => $taskList,
            'item' => $item,
            'kept' => $kept,
            'find' => $find,
            'found' => $found instanceof Refusal ? null : $found,
            'refusal' => $refusal,
        ])->render(), $refusal === null ? 200 : AdminAnswers::statusOf($refusal));
    }
}
