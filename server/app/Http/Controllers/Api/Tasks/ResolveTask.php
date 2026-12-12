<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Tasks;

use App\Http\Middleware\SetResponseStatus;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\Tasks\Tasks;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use App\Support\Tasks\TaskInPath;
use App\Support\Tasks\TaskListInPath;
use Illuminate\Http\Request;

/**
 * Resolve a task (docs/design.md QUE-2, LOG-5, SEC-28): a page of the system faults or the security
 * events task list sends it when a person presses Resolve. Only those two task lists' tasks have no fact that
 * changes, so only they are resolved; every other task list's task leaves when its fact changes and is refused.
 * A resolution covers every occurrence of the task so far, so the task leaves the task list and its count at
 * once, and an occurrence after it makes the task again, marked as come back. The log lines, the jobs and
 * the counts stay as they are. A key's resolution is kept as the key's. Nothing is left to answer
 * ({@see SetResponseStatus}, 204).
 */
final readonly class ResolveTask
{
    /**
     * @param  Tasks  $items  The task list's tasks.
     * @param  ActedByCaller  $actors  Who resolves it: the caller's person, or an integration key.
     */
    public function __construct(
        private Tasks $items,
        private ActedByCaller $actors,
    ) {}

    /**
     * Resolve it.
     *
     * @param  Request  $request  The request, which carries the caller.
     * @param  TaskListInPath  $taskListKey  The task list the path named.
     * @param  TaskInPath  $taskId  The task the path named, in the task list now.
     * @return null|Refusal Nothing, once resolved; a refusal with code `taskLeavesByFact` for a task of a
     *                      task list whose tasks leave when their fact changes.
     */
    public function __invoke(Request $request, TaskListInPath $taskListKey, TaskInPath $taskId): ?Refusal
    {
        $by = $this->actors->of(Caller::of($request));
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $resolved = $this->items->resolve($taskId, $by);

        return $resolved instanceof Refusal ? $resolved : null;
    }
}
