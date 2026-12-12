<?php

declare(strict_types=1);

namespace App\Contracts\Tasks;

use App\Support\PublicId;
use App\Support\Tasks\TaskDetails;
use App\Support\Tasks\TaskListDeclarations;

/**
 * Reads the tasks of one task list as they are now (docs/design.md QUE-2, P6): the contract through which the
 * part that owns a task list's fact gives the task list its tasks ({@see TaskListDeclarations}).
 *
 * A task is there because of a fact the owning part records, and is gone as soon as that fact changes:
 * nothing is stored to say a task is in a task list, and nobody ticks one off. A reader reads and never
 * writes, and gives each record once. The three reads agree: a task `find()` gives is one `tasks()`
 * gives, and `count()` is how many that is. `find()` reads the one record named, so what it costs does
 * not grow with the task list.
 */
interface TaskListReader
{
    /**
     * Every task of the task list now, in any order.
     *
     * @return list<TaskDetails>
     */
    public function list(): array;

    /**
     * How many tasks the task list has now.
     */
    public function count(): int;

    /**
     * The task about one record, while that record is in the task list.
     *
     * @param  PublicId  $recordId  The record's id, as a task gives it.
     * @return ?TaskDetails Null when no task of the task list is about that record now.
     */
    public function find(PublicId $recordId): ?TaskDetails;
}
