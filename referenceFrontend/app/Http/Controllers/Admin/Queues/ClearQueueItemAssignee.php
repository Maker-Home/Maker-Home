<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Queues;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\RecordTags;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/queues/{queueKey}/items/{queueItemId}/unassign`: Unassign in a row's More (docs/design.md
 * QUE-2, clearQueueItemAssignee): anyone who works the queue unassigns an item, whoever it is assigned to.
 * It goes with the item's version tag, and a refusal is drawn in the item's row.
 */
final readonly class ClearQueueItemAssignee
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
     * @param  Request  $request  The form's request.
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
            return $this->outcome->untagged($request, 'clearQueueItemAssignee', $form, $backTo);
        }
        $answer = $this->api->clearQueueItemAssignee($queue, $queueItemId, $etag);
        if ($answer instanceof Refusal) {
            return $this->outcome->refused($request, $answer, 'clearQueueItemAssignee', $form, $backTo);
        }

        return $this->outcome->shown($request, $backTo, ShowQueue::ITEMS);
    }
}
