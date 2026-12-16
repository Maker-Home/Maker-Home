<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\TaskLists;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\SetTaskAssigneeRequest;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\RecordTags;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/task-lists/{taskListKey}/tasks/{taskId}/assignee`: assign a task to a person, so that two
 * people do not work the same one (docs/design.md QUE-2, setTaskAssignee): Assign to me in a row's
 * More, which sends the signed-in person, or a person picked in Assign to… ({@see FindTaskAssignee}).
 * It goes with the task's version tag. A person who does not work the task list is refused, in the API's words,
 * in the task's row.
 */
final readonly class SetTaskAssignee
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
     * @param  Request  $request  The form's request, with the person's id.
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
            return $this->outcome->untagged($request, 'setTaskAssignee', $form, $backTo);
        }
        $result = $this->api->setTaskAssignee($taskList, $taskId, new SetTaskAssigneeRequest((string) FormInput::filled($request, 'personId')), $etag);
        if ($result instanceof Refusal) {
            return $this->outcome->refused($request, $result, 'setTaskAssignee', $form, $backTo);
        }

        return $this->outcome->shown($request, $backTo, ShowTaskList::ITEMS);
    }
}
