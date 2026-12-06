<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Queues;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\SetQueueItemAssigneeRequest;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\RecordTags;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/queues/{queueKey}/items/{queueItemId}/assignee`: assign an item to a person, so that two
 * people do not work the same one (docs/design.md QUE-2, setQueueItemAssignee): Assign to me in a row's
 * More, which sends the signed-in person, or a person picked in Assign to… ({@see FindQueueItemAssignee}).
 * It goes with the item's version tag. A person who does not work the queue is refused, in the API's words,
 * in the item's row.
 */
final readonly class SetQueueItemAssignee
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  QueueItemForm  $forms  The queue and the page to go back to.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     */
    public function __construct(
        private ApiClient $api,
        private QueueItemForm $forms,
        private FormOutcome $outcome,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form's request, with the person's id.
     * @param  string  $queueKey  The queue's key, from the path.
     * @param  string  $queueItemId  The item's id, from the path.
     */
    public function __invoke(Request $request, string $queueKey, string $queueItemId): RedirectResponse
    {
        $queue = $this->forms->queue($queueKey);
        $backTo = $this->forms->backTo($request, $queue);
        $form = QueueItemForm::name('row', $queueItemId);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'setQueueItemAssignee', $form, $backTo);
        }
        $answer = $this->api->setQueueItemAssignee($queue, $queueItemId, new SetQueueItemAssigneeRequest((string) FormInput::filled($request, 'personId')), $etag);
        if ($answer instanceof Refusal) {
            return $this->outcome->refused($request, $answer, 'setQueueItemAssignee', $form, $backTo);
        }

        return $this->outcome->shown($request, $backTo, ShowQueue::ITEMS);
    }
}
