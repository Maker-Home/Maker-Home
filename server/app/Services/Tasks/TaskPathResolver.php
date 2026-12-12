<?php

declare(strict_types=1);

namespace App\Services\Tasks;

use App\Contracts\PathRecordResolver;
use App\Support\Tasks\TaskInPath;
use App\Support\Tasks\TaskListInPath;

/**
 * Resolves `taskId` in a path (docs/design.md QUE-2, SEC-10): a task of the list named before it,
 * while it is in that task list now. A task that has left, like one that never was, is not found. The
 * task list's reader reads the one record named, so the work done before the permission step is small and
 * the same whatever the task list holds.
 */
final readonly class TaskPathResolver implements PathRecordResolver
{
    /**
     * @param  Tasks  $items  The task lists' tasks.
     */
    public function __construct(private Tasks $items) {}

    /**
     * The task an id names, in the task list the path named before it.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  The task list, as `taskListKey`.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?TaskInPath
    {
        $taskList = $resolvedBefore['taskListKey'] ?? null;

        return $taskList instanceof TaskListInPath ? $this->items->find($taskList, $value) : null;
    }

    /**
     * The record it is a part of: it narrows to the `taskListKey` before it, and answers another's as none.
     */
    #[\Override]
    public function parentParameter(): string
    {
        return 'taskListKey';
    }
}
