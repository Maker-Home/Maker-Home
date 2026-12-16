<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\TaskLists;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\Enums\PageReason;
use App\Services\Admin\AdminResponses;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Admin\RespondsWith;
use App\Support\Api\ShownRefusal;
use App\Support\Kit\Combobox;
use App\Support\Search\TypedWords;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/task-lists/{taskListKey}/tasks/{taskId}/assignee/find`, and the same by POST: Assign to…, from a
 * row's More (docs/design.md QUE-2): the kit's search of the roll by the words of a name or an email
 * address (listPeople), ten at a time by its own cursor, only once enough is typed. Each person found has
 * Assign, a form that assigns the task to them with the task's version tag ({@see SetTaskAssignee}) and
 * goes back to the task list's page; a person who does not work the task list is refused there, in the
 * API's words, in the task's row. The task is read from the page of the list it was shown on
 * ({@see TaskOfPage}); one that page no longer holds is answered as not found. Its box is the kit's
 * combobox, which asks this page by POST as a person types and reads its rows; with script off it is a GET
 * form, and each search is a page of its own.
 */
#[RespondsWith(PageReason::ScriptCall)]
final readonly class FindTaskAssignee
{
    /** The page's title. */
    public const string TITLE = 'Assign to';

    /** What the page says of a task the page of the list no longer holds. */
    public const string GONE = 'That task is no longer on this page of the list. Go back to the task list and find it again.';

    /** The query's name of the search's cursor. */
    public const string FOUND_CURSOR = 'foundCursor';

    /**
     * @param  TaskForm  $forms  The task list the path names.
     * @param  TaskOfPage  $items  The task.
     * @param  ApiPool  $pool  The request's reads.
     * @param  AdminResponses  $pages  The page for a refusal.
     * @param  RefusalsForPeople  $refusals  A refused search as the page shows it.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private TaskForm $forms,
        private TaskOfPage $items,
        private ApiPool $pool,
        private AdminResponses $pages,
        private RefusalsForPeople $refusals,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the list's assignee, order and cursor, the words and the search's cursor in its query, or the words in its body for a POST.
     * @param  string  $taskListKey  The task list's key, from the path.
     * @param  string  $taskId  The task's id, from the path.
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
            return $this->pages->shownRefusedPage(new ShownRefusal('notFound', self::GONE), self::TITLE);
        }
        $words = TypedWords::sent($request);
        $found = $words->askable() ? $this->pool->listPeople($words->text, cursor: FormInput::query($request, self::FOUND_CURSOR), limit: Combobox::ROWS, returnTotalSize: true)->answer() : null;
        $refusal = $found instanceof Refusal ? $this->refusals->forPerson($found, 'listPeople') : null;

        return new Response($this->views->make('admin.taskLists.findAssignee', [
            'taskList' => $taskList,
            'item' => $item,
            'kept' => $kept,
            'words' => $words->text,
            'found' => $found instanceof Refusal ? null : $found,
            'refusal' => $refusal,
        ])->render(), $refusal === null ? 200 : AdminResponses::statusOf($refusal));
    }
}
