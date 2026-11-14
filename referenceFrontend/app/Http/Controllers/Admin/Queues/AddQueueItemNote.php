<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Queues;

use App\ApiClient\AddQueueItemNoteRequest;
use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/queues/{queueKey}/items/{queueItemId}/notes`: add a note to an item (docs/design.md
 * QUE-2, addQueueItemNote). The text is sent as it was typed; the API checks it. The form carries the
 * idempotency key its page drew, so a second press adds no second note (API-4, R64).
 */
final readonly class AddQueueItemNote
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
     * @param  Request  $request  The form's request, with the note's text.
     * @param  string  $queueKey  The queue's key, from the path.
     * @param  string  $queueItemId  The item's id, from the path.
     */
    public function __invoke(Request $request, string $queueKey, string $queueItemId): RedirectResponse
    {
        $queue = $this->forms->queue($queueKey);
        $backTo = $this->forms->backTo($request, $queue);
        $text = $request->input('text');
        $answer = $this->api->addQueueItemNote($queue, $queueItemId, new AddQueueItemNoteRequest(is_string($text) ? $text : ''), FormInput::filled($request, IdempotencyKeys::FIELD));
        if ($answer instanceof Refusal) {
            return $this->outcome->refused($request, $answer, 'addQueueItemNote', QueueItemForm::name('note', $queueItemId), $backTo);
        }

        return $this->outcome->done($request, $backTo, 'The note was added.');
    }
}
