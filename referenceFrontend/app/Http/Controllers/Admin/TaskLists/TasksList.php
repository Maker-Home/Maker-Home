<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\TaskLists;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\TaskListKey;
use App\ApiClient\Tasks;
use App\ApiClient\TaskSort;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListOrder;
use App\Support\Admin\Lists\ListQuery;

/**
 * The list of a task list's tasks as it declares itself (docs/design.md ADM-1, QUE-2, listTasks): its one
 * filter, the assignee, a person's pill shown from the start that offers Me, Unassigned and the kit's search
 * of the roll; its two orders, the oldest first, which is the API's own, and the newest first; and the task list,
 * whose key the page's path names, so the bar draws nothing for it and every address it builds carries it. It
 * has no search, no built-in views, no report and no stepping, since the operation takes none of them. It
 * asks the API for a page of the task list's tasks with the query as the list's reader kept it.
 */
final readonly class TasksList
{
    /** The named route of the list. */
    public const string ROUTE = 'admin.taskLists.show';

    /** The operation that answers the list. */
    public const string OPERATION = 'listTasks';

    /** The route's parameter of the task list, by its key. */
    public const string TASK_LIST = 'taskListKey';

    /** The address's field of the assignee: a person's id, or `none` for nobody. */
    public const string ASSIGNEE = 'assigneeId';

    /** The value of the assignee that keeps the tasks assigned to nobody. */
    public const string UNASSIGNED = 'none';

    /** The fields of the list's address a form on a task carries back, so the page comes back as it was. */
    public const array KEPT = [self::ASSIGNEE, ListDeclaration::SORT, ListDeclaration::CURSOR];

    /**
     * @param  ApiClient  $api  The API.
     */
    public function __construct(
        private ApiClient $api,
    ) {}

    /**
     * The list's declaration, which TaskListsAdminServiceProvider registers.
     */
    public static function declaration(): ListDeclaration
    {
        return new ListDeclaration(
            routeName: self::ROUTE,
            operation: self::OPERATION,
            filters: [
                ListFilter::person(self::ASSIGNEE, 'Assignee')->withMe()->withChoices([self::UNASSIGNED => 'Unassigned'])->shownFromStart(),
                ListFilter::text(self::TASK_LIST, 'List')->setElsewhere(),
            ],
            orders: [
                new ListOrder(TaskSort::Since->value, 'Oldest first'),
                new ListOrder(TaskSort::MinusSince->value, 'Newest first'),
            ],
            routeParameters: [self::TASK_LIST],
        );
    }

    /**
     * A page of the task list's tasks.
     *
     * @param  TaskListKey  $taskList  The task list.
     * @param  ListQuery  $query  The list's query, its page included.
     */
    public function page(TaskListKey $taskList, ListQuery $query): Tasks|Refusal
    {
        return $this->api->listTasks(
            $taskList,
            $query->get(self::ASSIGNEE),
            TaskSort::tryFrom($query->get(ListDeclaration::SORT) ?? ''),
            $query->get(ListDeclaration::CURSOR),
            returnTotalSize: true,
        );
    }
}
