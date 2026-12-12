<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Tasks;

use App\Http\Requests\Tasks\SetTaskAssigneeRequest;
use App\Http\Resources\Tasks\Task;
use App\Models\People\Person;
use App\Services\Permissions\PersonMentions;
use App\Services\Tasks\Tasks;
use App\Services\Tasks\VisibleTasks;
use App\Support\Api\Caller;
use App\Support\Api\InputRecords;
use App\Support\Refusal;
use App\Support\Tasks\TaskInPath;
use App\Support\Tasks\TaskListInPath;

/**
 * Assign a task (docs/design.md QUE-2), so that two people do not work the same one: a page of the
 * task list sends it when a person presses Assign to me, or picks another person who works the task list. It sets
 * the task's assignee whole, whoever it was assigned to before; sent twice it is the same as once. The task
 * answers as it now stands, with its new tag.
 */
final readonly class SetTaskAssignee
{
    /**
     * @param  Tasks  $items  The task list's tasks.
     * @param  VisibleTasks  $given  Which tasks, and which facts that lead to where one is worked, the caller is given.
     * @param  PersonMentions  $mentions  Whose mentions the caller is given.
     */
    public function __construct(
        private Tasks $items,
        private VisibleTasks $given,
        private PersonMentions $mentions,
    ) {}

    /**
     * Assign it.
     *
     * @param  SetTaskAssigneeRequest  $request  The person.
     * @param  TaskListInPath  $taskListKey  The task list the path named.
     * @param  TaskInPath  $taskId  The task the path named, in the task list now.
     * @return Task|Refusal A refusal with code `personDoesNotWorkTaskList` for a person who holds none of
     *                      the task list's roles, or is suspended, and alike for an id of nobody.
     */
    public function __invoke(SetTaskAssigneeRequest $request, TaskListInPath $taskListKey, TaskInPath $taskId): Task|Refusal
    {
        $person = InputRecords::of($request)->one('personId', Person::class);
        if (! $person instanceof Person) {
            return Tasks::personDoesNotWorkTaskList();
        }
        $assigned = $this->items->assign($taskId, $person);
        if ($assigned instanceof Refusal) {
            return $assigned;
        }

        return Task::of($taskListKey->declaration->key, $assigned, $this->mentions->givenTo(Caller::of($request)), $this->given->getDetailsFor(Caller::of($request)));
    }
}
