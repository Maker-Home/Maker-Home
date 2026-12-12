<?php

declare(strict_types=1);

namespace App\Contracts\Tasks;

use App\Support\Api\CursorPager;
use App\Support\Tasks\TaskDetails;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * A task list reader that can read one page of its tasks in the database (docs/design.md QUE-2; the API's
 * rule that every list has a limit on what one call costs): what one page costs then does not grow with
 * the task list. A reader whose fact is decided in PHP, person by person, cannot, and reads whole.
 *
 * It gives the query of its tasks in the order every task list's list is in: the moment the fact began, then
 * the record's id, compared byte by byte. The shared pager pages it ({@see CursorPager::page()}).
 * Each order expression is selected under a name, and the query ordered by those names, so the pager can
 * compare a row with the cursor.
 */
interface PagedTaskListReader extends TaskListReader
{
    /**
     * The query of the task list's tasks, in the order of the task list's list.
     *
     * @return EloquentBuilder<covariant Model>|QueryBuilder
     */
    public function getOrderedQuery(): EloquentBuilder|QueryBuilder;

    /**
     * The tasks of rows the query read, in their order.
     *
     * @param  list<object>  $rows  The rows.
     * @return list<TaskDetails>
     */
    public function getTasksFromRows(array $rows): array;
}
