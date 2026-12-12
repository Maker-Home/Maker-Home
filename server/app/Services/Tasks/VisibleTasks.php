<?php

declare(strict_types=1);

namespace App\Services\Tasks;

use App\Contracts\Authorizer;
use App\Contracts\Permissions\BatchVisibility;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TaskListKey;
use App\Support\Api\Caller;
use App\Support\Permissions\ToldClasses;
use App\Support\Tasks\TaskDetails;
use App\Support\Tasks\TaskDetailsShown;

/**
 * Which of a task list's tasks a caller is given, and which of the facts that lead to where a task is worked they
 * see (docs/design.md SEC-6, SEC-11, R106), as the permission function answers it: for every person on a
 * task list's tasks at once, so a list or a count reads no more with more people on it.
 *
 * A task about a person is given only to a caller who may see everything the task tells of that person,
 * the classes its task list declares ({@see TaskListKey::tells()}); any other caller is not given the task at
 * all, so the person on a task that is given is always shown. That is the rule the permission function
 * asks of a task a path names ({@see ToldClasses}), so a task not given in a list is not found by its
 * id either. A task list that tells nothing private of its person gives every task to whoever holds the task list. The
 * other people a task names, who took it and who wrote its notes, are references (docs/design.md SEC-10).
 */
final readonly class VisibleTasks
{
    /**
     * @param  Authorizer  $permissions  Says which classes the caller sees.
     * @param  BatchVisibility  $many  Says it for many people at once.
     */
    public function __construct(
        private Authorizer $permissions,
        private BatchVisibility $many,
    ) {}

    /**
     * Which of the facts that lead to where a task is worked a caller may see, each asked once.
     *
     * @param  Caller  $caller  Who is calling.
     */
    public function getDetailsFor(Caller $caller): TaskDetailsShown
    {
        return new TaskDetailsShown(
            $this->permissions->checkAllRecords($caller, Permission::SystemSecurityEventView) === true,
            $this->permissions->checkAllRecords($caller, Permission::SystemPluginFaultView) === true,
            $this->permissions->checkAllRecords($caller, Permission::SystemBackupView) === true,
        );
    }

    /**
     * Which of a task list's tasks a caller is given.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  TaskListKey  $taskList  The task list.
     * @return ?\Closure(list<TaskDetails>): list<TaskDetails> Of some tasks, those given, in their order, with
     *                                                         what the caller sees of every person on them
     *                                                         read at once; null when the caller is given
     *                                                         every task: the task list tells nothing of a person,
     *                                                         or the caller may see all it tells of everyone.
     */
    public function itemsGiven(Caller $caller, TaskListKey $taskList): ?\Closure
    {
        $tells = $taskList->tells();
        $everyone = true;
        foreach ($tells as $class) {
            $everyone = $everyone && $this->permissions->checkAllRecords($caller, $class->getVisibilityPermission()) === true;
        }
        if ($everyone) {
            return null;
        }

        return function (array $details) use ($caller, $tells): array {
            $people = [];
            foreach ($details as $detail) {
                if ($detail->person !== null) {
                    $people[$detail->person->public_id] = $detail->person;
                }
            }
            $visible = $this->many->listVisibleClasses($caller, array_values($people));

            return array_values(array_filter($details, static fn (TaskDetails $detail): bool => $detail->person === null || ToldClasses::isAllVisible($tells, $visible[$detail->person->public_id] ?? [])));
        };
    }
}
