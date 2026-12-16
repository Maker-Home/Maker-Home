<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\TaskLists;

use App\ApiClient\AddTaskNoteRequest;
use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/task-lists/{taskListKey}/tasks/{taskId}/notes`: add a note to a task (docs/design.md
 * QUE-2, addTaskNote), from the task's notes in the modal ({@see ShowTaskNotes}). The text is sent
 * as it was typed; the API checks it. The form carries the idempotency key its page drew, so a second press
 * adds no second note (API-4, R64). Saved, it goes back to the task list's page, whose rows show the new count;
 * refused, back to the notes, in the API's words beside the field.
 */
final readonly class AddTaskNote
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  TaskForm  $forms  The task list and the page to go back to.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  UrlGenerator  $urls  The notes' page.
     */
    public function __construct(
        private ApiClient $api,
        private TaskForm $forms,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form's request, with the note's text.
     * @param  string  $taskListKey  The task list's key, from the path.
     * @param  string  $taskId  The task's id, from the path.
     */
    public function __invoke(Request $request, string $taskListKey, string $taskId): RedirectResponse
    {
        $taskList = $this->forms->taskList($taskListKey);
        $backTo = $this->forms->backTo($request, $taskList);
        $notes = $this->urls->route('admin.taskLists.notes', ['taskListKey' => $taskList->value, 'taskId' => $taskId, ...TaskForm::kept($request->all())]);
        $text = $request->input('text');
        $result = $this->api->addTaskNote($taskList, $taskId, new AddTaskNoteRequest(is_string($text) ? $text : ''), FormInput::filled($request, IdempotencyKeys::FIELD));
        if ($result instanceof Refusal) {
            return $this->outcome->refused($request, $result, 'addTaskNote', TaskForm::name('note', $taskId), $notes);
        }

        return $this->outcome->done($request, $backTo, 'Note added');
    }
}
