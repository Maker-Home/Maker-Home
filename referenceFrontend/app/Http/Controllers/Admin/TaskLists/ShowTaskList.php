<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\TaskLists;

use App\ApiClient\Refusal;
use App\ApiClient\Task;
use App\ApiClient\TaskListKey;
use App\Http\Controllers\Admin\Money\Payments\RefundOfItem;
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
 * `GET /admin/taskLists/{taskListKey}`: a task list's tasks (docs/design.md QUE-2, listTasks) as one table, each
 * with what it is about and the way to where it is fixed ({@see RecordLinks}), its details, since when, or on
 * a task list that counts repeats its count, first seen and last seen, its assignee and its notes, with Resolve on
 * such a task list, and Assign to me, Assign to…, Unassign and Add note on every one. Whether the task list counts
 * repeats is read from its tasks, each of which then carries its count. The list pages by the API's cursor,
 * and is drawn from what it declares ({@see TasksList}): its address is read by the list's reader, and
 * over the tasks stands the list's bar ({@see ListBars}) with the Assignee pill, sent by its Apply, and Sort;
 * an address the reader had to mend is answered with a redirect to the address as mended. A task leaves
 * when its fact changes, or, on a task list that counts repeats, when it is resolved. A holder of the task list's
 * settings is led to them. A task about a registration says its class, its first day and what it needs,
 * and leads to the registration ({@see NotEarnedItems}). A task about an instructor's request says what was
 * asked and the class with its first day, and leads to the request ({@see ChangeRequestItems}). A task
 * about an event whose attendance is due says the class, its first day and who teaches it, and leads to its
 * attendance page ({@see AttendanceDueItems}). A task of the task lists of class demand names its course, its
 * class or what an offer to teach is for ({@see ClassDemandItems}). A payment's task whose refund for a
 * canceled event was not made says why, with what is owed back, and offers the payment's own Refund (not for
 * one paid outside this site) and Record a refund made outside, each in a modal holding the amount owed and
 * the task's lines ({@see RefundOfItem}), drawn disabled for a person who may not refund. A refund made
 * outside, saved, redraws the tasks in place; a refund ordered leads on to the order's page, where it is
 * confirmed, as from the payment's page. A task of the task list out of step with the source says what the
 * source should show of its person and the two days paid through (TaskListWords::sourceRollWanted()), and leads
 * to the membership's page as well as to the person's ({@see RecordLinks::leadsOn()}).
 *
 * Resolve, Assign to me and Unassign act in place (public/assets/parts.js), and so does a save of a note, of
 * a refund made outside or of the task list's settings in their modal: each redraws the tasks ({@see ITEMS}),
 * with its refusal in the task's row, or, for a task no longer on the page, at the top of the tasks.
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
     * @param  AttendanceDueItems  $attendanceDue  What a task about an event whose attendance is due says, and where it leads.
     * @param  ClassDemandItems  $classDemand  What a task of the task lists of class demand says, and where it leads.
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
        private ClassDemandItems $classDemand,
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
            return new RedirectResponse($this->bars->address($list, $query, null), 303);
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
