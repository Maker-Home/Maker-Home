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
 * `GET /admin/task-lists/{taskListKey}/tasks/{taskId}/assignee/find`, and the same by POST as the combobox asks
 * as a person types: find the person to assign a task to, by the words of a name or an email address
 * (QUE-2, listPeople), ten at a time by its own cursor, once enough is typed. Each person found has Assign,
 * which sends the task's version tag; a person who does not work the task list is refused there, in the
 * API's words. The task is read from the page of the list it was shown on; one gone from that page is
 * answered as not found.
 */
#[RespondsWith(PageReason::ScriptCall)]
final readonly class FindTaskAssignee
{
    /** The page's title. */
    public const string TITLE = 'Assign to';

    /** What the page says of a task that is gone from the page of the list. */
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
