<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\TaskLists;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\RecordTags;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/task-lists/{taskListKey}/tasks/{taskId}/unassign`: Unassign in a row's More (docs/design.md
 * QUE-2, clearTaskAssignee): anyone who works the task list unassigns a task, whoever it is assigned to.
 * It goes with the task's version tag, and a refusal is drawn in the task's row.
 */
final readonly class ClearTaskAssignee
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  TaskForm  $forms  The task list and the page to go back to.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     */
    public function __construct(
        private ApiClient $api,
        private TaskForm $forms,
        private FormOutcome $outcome,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form's request.
     * @param  string  $taskListKey  The task list's key, from the path.
     * @param  string  $taskId  The task's id, from the path.
     */
    public function __invoke(Request $request, string $taskListKey, string $taskId): RedirectResponse
    {
        $taskList = $this->forms->taskList($taskListKey);
        $backTo = $this->forms->backTo($request, $taskList);
        $form = TaskForm::name('row', $taskId);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'clearTaskAssignee', $form, $backTo);
        }
        $result = $this->api->clearTaskAssignee($taskList, $taskId, $etag);
        if ($result instanceof Refusal) {
            return $this->outcome->refused($request, $result, 'clearTaskAssignee', $form, $backTo);
        }

        return $this->outcome->shown($request, $backTo, ShowTaskList::ITEMS);
    }
}
