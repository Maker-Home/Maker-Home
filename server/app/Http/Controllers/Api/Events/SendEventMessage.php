<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Events;

use App\Http\Requests\Events\SendEventMessageRequest;
use App\Http\Resources\Events\EventMessageSent;
use App\Models\Events\Event;
use App\Services\Events\EventRegistrantMessages;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Message the class (docs/design.md EVT-11, EVT-46, NTF-3): a message to the people registered for an event,
 * each told on the channels they chose, a guardian of one under 18 among them, and written into each
 * registration's thread where it has one open, so a reply comes back there. The answer is how many people it
 * told; nobody is named in it. The idempotency key is required, so a message sent twice is sent once.
 *
 * An integration key given the permission sends one as a person does, and each thread records the key as who
 * wrote it (API-22).
 */
final readonly class SendEventMessage
{
    /**
     * @param  EventRegistrantMessages  $messages  Sends it.
     * @param  ActedByCaller  $actors  Who sends it: the caller's person, or an integration key.
     */
    public function __construct(
        private EventRegistrantMessages $messages,
        private ActedByCaller $actors,
    ) {}

    /**
     * Send it.
     *
     * @param  SendEventMessageRequest  $request  The message.
     * @param  Event  $eventId  The event the path names.
     * @return EventMessageSent|Refusal A refusal with code `eventCanceled` for a canceled event.
     */
    public function __invoke(SendEventMessageRequest $request, Event $eventId): EventMessageSent|Refusal
    {
        $caller = Caller::of($request);
        $by = $this->actors->of($caller);
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $told = $this->messages->send($eventId, $request->subject(), $request->body(), $caller, $by);

        return $told instanceof Refusal ? $told : new EventMessageSent($told);
    }
}
