<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\TaskLists;

use App\ApiClient\Refusal;
use App\ApiClient\Task;
use App\ApiClient\TaskListKey;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\FormInput;
use App\Support\Admin\Lists\ListBars;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListReader;
use App\Support\Admin\Lists\ListRegistry;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /admin/task-lists/{taskListKey}`: a task list's tasks (QUE-2, listTasks), each with what it is about
 * and the way to where it is fixed, its details, since when, its assignee and its notes, with Resolve on a
 * task list that counts repeats and Assign to me, Assign to…, Unassign and Add note on every one.
 *
 * The list pages by the API's cursor and is drawn from what it declares, filtered by Assignee and sorted; an
 * address the reader had to mend is answered as a redirect to the address as mended. Whether the task list
 * counts repeats is read from its tasks, each of which then carries its count. A task about a registration,
 * an instructor's request, a session whose attendance is due or class demand says its record in words read
 * for it, and leads there. A payment's task whose refund for a canceled session was not made offers the
 * payment's own Refund and Record a refund made outside, drawn disabled for a person who may not refund. Each
 * act redraws the tasks in place, with its refusal in the task's row, or, for a task gone from the page, at
 * the top of the tasks.
 */
final readonly class ShowTaskList
{
    /** The part that holds the task list's tasks and their pager, which every form of a task redraws. */
    public const string ITEMS = 'tasksList';

    /**
     * @param  CurrentPerson  $access  Who the person is, to assign a task to them, and what they may call.
     * @param  AdminResponses  $pages  The page for a refusal.
     * @param  RecordLinks  $links  Where each task leads.
     * @param  NotEarnedItems  $notEarned  What a task about a registration says, and where it leads.
     * @param  Factory  $views  Blade.
     * @param  ChangeRequestItems  $changeRequests  What a task about an instructor's request says, and where it leads.
     * @param  AttendanceDueItems  $attendanceDue  What a task about a session whose attendance is due says, and where it leads.
     * @param  DemandItems  $classDemand  What a task of the task lists of class demand says, and where it leads.
     * @param  TasksList  $list  The list's calls to the API.
     * @param  ListRegistry  $lists  The registered lists, this one among them.
     * @param  ListBars  $bars  The list's bar.
     */
    public function __construct(
        private CurrentPerson $access,
        private AdminResponses $pages,
        private RecordLinks $links,
        private NotEarnedItems $notEarned,
        private Factory $views,
        private ChangeRequestItems $changeRequests,
        private AttendanceDueItems $attendanceDue,
        private DemandItems $classDemand,
        private TasksList $list,
        private ListRegistry $lists,
        private ListBars $bars,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the filter and the cursor in its query.
     * @param  string  $taskListKey  The task list's key, from the path.
     *
     * @throws NotFoundHttpException For a key that is no task list's.
     */
    public function __invoke(Request $request, string $taskListKey): Response|RedirectResponse
    {
        $taskList = TaskListKey::tryFrom($taskListKey) ?? throw new NotFoundHttpException;
        $list = $this->lists->named(TasksList::ROUTE, TasksList::OPERATION);
        $fixed = [TasksList::TASK_LIST => $taskList->value];
        $query = $this->bars->shownOnly($list, ListReader::read($list, $request->query->all(), $fixed));
        $asked = FormInput::query($request, ListDeclaration::VIEW);
        $view = $asked !== null && $this->bars->namesView($list, $asked) ? $asked : null;
        $mended = $this->bars->mended($list, $request->query->all(), $query, $view);
        if ($mended !== null) {
            return new RedirectResponse($mended, 303);
        }
        $bar = $this->bars->bar($list, $query, $view);
        if ($bar->openView !== $view) {
            return new RedirectResponse($this->bars->url($list, $query, null), 303);
        }
        $cursor = $query->get(ListDeclaration::CURSOR);
        $items = $this->list->page($taskList, $query);
        if ($items instanceof Refusal) {
            return $this->pages->refusedPage($items, 'listTasks', 'Needs attention');
        }

        $links = [];
        foreach ($items->items as $item) {
            $links[$item->id] = $item->person === null || RecordLinks::leadsOn($item) ? $this->links->for($item) : null;
        }
        $notEarned = [...$this->notEarned->of($items->items), ...$this->changeRequests->of($items->items, $this->bars->from($list, $query)), ...$this->attendanceDue->of($items->items), ...$this->classDemand->of($items->items)];
        foreach ($notEarned as $itemId => $shown) {
            $links[$itemId] = $shown['link'];
        }

        return new Response($this->views->make('admin.taskLists.show', [
            'taskList' => $taskList,
            'items' => $items,
            'bar' => $bar,
            'resolvable' => array_filter($items->items, static fn (Task $item): bool => $item->count !== null) !== [],
            'kept' => TaskForm::kept($request->query->all()),
            'listQuery' => array_diff_key(TaskForm::kept($request->query->all()), [ListDeclaration::CURSOR => true]),
            'mayFindPeople' => $this->access->mayCall('listPeople'),
            'cursor' => $cursor,
            'personId' => $this->access->id(),
            'links' => $links,
            'notEarned' => $notEarned,
        ])->render());
    }
}
