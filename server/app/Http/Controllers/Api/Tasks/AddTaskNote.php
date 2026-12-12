<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Tasks;

use App\Http\Requests\Tasks\AddTaskNoteRequest;
use App\Http\Resources\Tasks\Task;
use App\Services\People\CallingPerson;
use App\Services\Permissions\PersonMentions;
use App\Services\Tasks\Tasks;
use App\Services\Tasks\VisibleTasks;
use App\Support\Api\Caller;
use App\Support\Tasks\TaskInPath;
use App\Support\Tasks\TaskListInPath;

/**
 * Add a note to a task (docs/design.md QUE-2): the task answers with every note it has, the new
 * one last.
 */
final readonly class AddTaskNote
{
    /**
     * @param  Tasks  $items  The task list's tasks.
     * @param  CallingPerson  $callers  Who writes it.
     * @param  VisibleTasks  $given  Which tasks, and which facts that lead to where one is worked, the caller is given.
     * @param  PersonMentions  $mentions  Whose mentions the caller is given.
     */
    public function __construct(
        private Tasks $items,
        private CallingPerson $callers,
        private VisibleTasks $given,
        private PersonMentions $mentions,
    ) {}

    /**
     * Add it.
     *
     * @param  AddTaskNoteRequest  $request  The note.
     * @param  TaskListInPath  $taskListKey  The task list the path named.
     * @param  TaskInPath  $taskId  The task the path named, in the task list now.
     */
    public function __invoke(AddTaskNoteRequest $request, TaskListInPath $taskListKey, TaskInPath $taskId): Task
    {
        $state = $this->items->addNote($taskId, $this->callers->of($request), $request->text());

        return Task::of($taskListKey->declaration->key, $state, $this->mentions->givenTo(Caller::of($request)), $this->given->getDetailsFor(Caller::of($request)));
    }
}
