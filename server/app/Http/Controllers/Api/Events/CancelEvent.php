<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Events;

use App\Http\Requests\Events\CancelEventRequest;
use App\Http\Resources\Events\ManagedEvent;
use App\Models\Events\Event;
use App\Services\Events\EventAnswers;
use App\Services\Events\EventAudiences;
use App\Services\Events\EventBook;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Cancel an event, with a reason (docs/design.md EVT-8): it frees its area, a published one stays on the
 * calendar, marked canceled with the reason, until it is over, and `event.canceled` is announced for a
 * published one. No notice is sent: nobody is registered yet. One canceled already is answered as it
 * stands.
 */
final readonly class CancelEvent
{
    /**
     * @param  EventBook  $book  The events.
     * @param  EventAnswers  $answers  The answer.
     * @param  EventAudiences  $audiences  Which price the caller would pay.
     */
    public function __construct(
        private EventBook $book,
        private EventAnswers $answers,
        private EventAudiences $audiences,
    ) {}

    /**
     * Cancel it.
     *
     * @param  CancelEventRequest  $request  Why.
     * @param  Event  $eventId  The event the path names.
     * @return ManagedEvent|Refusal A refusal with code `eventEnded` for an event that is over.
     */
    public function __invoke(CancelEventRequest $request, Event $eventId): ManagedEvent|Refusal
    {
        $event = $this->book->cancel($eventId, $request->reason());

        return $event instanceof Refusal ? $event : $this->answers->managed([$event], $this->audiences->viewerOf(Caller::of($request)))[0];
    }
}
