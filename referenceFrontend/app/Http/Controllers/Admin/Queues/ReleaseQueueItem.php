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
 * `POST /admin/queues/{queueKey}/items/{queueItemId}/release`: let go of an item the person took
 * (docs/design.md QUE-2, releaseQueueItem). One another person took is refused, in the API's words.
 */
final readonly class ReleaseQueueItem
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
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'releaseQueueItem', QueueItemForm::name('release', $queueItemId), $backTo);
        }
        $answer = $this->api->releaseQueueItem($queue, $queueItemId, $etag);
        if ($answer instanceof Refusal) {
            return $this->outcome->refused($request, $answer, 'releaseQueueItem', QueueItemForm::name('release', $queueItemId), $backTo);
        }

        return $this->outcome->done($request, $backTo, 'You let go of the item.');
    }
}
