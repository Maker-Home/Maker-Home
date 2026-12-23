<?php

declare(strict_types=1);

namespace App\Services\Tasks;

use App\Contracts\PathRecordResource;
use App\Http\Controllers\Api\Tasks\ListTasks;
use App\Http\Resources\Tasks\Task;
use App\Services\Permissions\PersonMentions;
use App\Support\Api\Caller;
use App\Support\Api\ReadPermission;
use App\Support\Api\ResolvedPath;
use App\Support\Tasks\TaskInPath;

/**
 * A task of a task list as a row of its task list's list gives it to the caller, built again under the task's
 * lock, for the check of the `If-Match` of an assignment, an unassignment or a resolution (API-26, QUE-2).
 *
 * It takes the lock each of those writes holds, and gives the row the list gives, since a task has no read of
 * its own. A caller without the list's permission drew no version, and is asked no tag.
 */
final readonly class TaskRecordResource implements PathRecordResource
{
    /** The path parameter that names a task of a task list. */
    public const string PARAMETER = 'taskId';

    /**
     * @param  Tasks  $items  Holds the task, and gives it as it then stands.
     * @param  VisibleTasks  $shown  Which tasks, and which facts that lead to where one is worked, the caller is given.
     * @param  PersonMentions  $mentions  Whose mentions the caller is given.
     * @param  ReadPermission  $reads  Whether the caller holds the permission the list declares.
     */
    public function __construct(
        private Tasks $items,
        private VisibleTasks $shown,
        private PersonMentions $mentions,
        private ReadPermission $reads,
    ) {}

    /**
     * Lock the task the path names, and answer it as a row of its list; nothing where the list would refuse.
     *
     * @param  ResolvedPath  $path  The path's records, the task among them.
     * @param  Caller  $caller  Who is calling.
     */
    #[\Override]
    public function lockAndGet(ResolvedPath $path, Caller $caller): ?Task
    {
        $named = $path->records[self::PARAMETER] ?? null;
        if (! $named instanceof TaskInPath || ! $this->reads->isGrantedFor($caller, ListTasks::class, $named)) {
            return null;
        }
        $this->items->lock($named);

        return Task::of($named->taskList->declaration->key, $this->items->state($named), $this->mentions->givenTo($caller), $this->shown->getDetailsFor($caller));
    }
}
