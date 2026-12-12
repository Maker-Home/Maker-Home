<?php

declare(strict_types=1);

namespace App\Services\Tasks;

use App\Contracts\PathRecordResource;
use App\Http\Controllers\Api\Tasks\ReadTaskList;
use App\Http\Resources\Tasks\TaskList;
use App\Support\Api\Caller;
use App\Support\Api\ReadPermission;
use App\Support\Api\ResolvedPath;
use App\Support\Tasks\TaskListInPath;

/**
 * A task list as its read gives it to the caller, built again under its record's lock, for the check of a change
 * of its settings' `If-Match` (docs/design.md API-26, QUE-3): its record locked as the change locks it, and
 * what {@see ReadTaskList} answers of the task list as it then stands. A caller without the read's permission drew no
 * version, and is asked no tag.
 */
final readonly class TaskListRecordResource implements PathRecordResource
{
    /** The path parameter that names a task list. */
    public const string PARAMETER = 'taskListKey';

    /**
     * @param  TaskListSettings  $settings  Holds the task list's record, and gives the task list as it then stands.
     * @param  Tasks  $items  Counts its tasks.
     * @param  VisibleTasks  $shown  Which tasks the caller is given.
     * @param  ReadPermission  $reads  Whether the caller holds the permission the read declares.
     */
    public function __construct(
        private TaskListSettings $settings,
        private Tasks $items,
        private VisibleTasks $shown,
        private ReadPermission $reads,
    ) {}

    /**
     * Lock the task list the path names, and answer it as its read would; nothing where the read would refuse.
     *
     * @param  ResolvedPath  $path  The path's records, the task list among them.
     * @param  Caller  $caller  Who is calling.
     */
    #[\Override]
    public function lockAndGet(ResolvedPath $path, Caller $caller): ?TaskList
    {
        $named = $path->records[self::PARAMETER] ?? null;
        if (! $named instanceof TaskListInPath || ! $this->reads->isGrantedFor($caller, ReadTaskList::class, $named)) {
            return null;
        }
        $taskList = $this->settings->lock($named->declaration);

        return TaskList::of($taskList, $this->items->summary($taskList, $this->shown->itemsGiven($caller, $taskList->declaration->key)));
    }
}
