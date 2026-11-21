<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Events;

use App\Http\Requests\Events\CancelEventRequest;
use App\Http\Resources\Calendar\CalendarEvent;
use App\Models\Events\Event;
use App\Services\Events\EventBook;
use App\Services\Events\EventReadAnswers;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Cancel an event, with a reason (docs/design.md EVT-8): it frees its area, a published one stays on the
 * calendar, marked canceled with the reason, until it is over, and `event.canceled` is announced for a
 * published one. No notice is sent: nobody is registered yet. One canceled already is answered as it
 * stands.
 *
 * It answers the event as reading it gives it to the caller.
 */
final readonly class CancelEvent
{
    /**
     * @param  EventBook  $book  The events.
     * @param  EventReadAnswers  $answers  The answer, as reading the event gives it to the caller.
     */
    public function __construct(
        private EventBook $book,
        private EventReadAnswers $answers,
    ) {}

    /**
     * Cancel it.
     *
     * @param  CancelEventRequest  $request  Why.
     * @param  Event  $eventId  The event the path names.
     * @return CalendarEvent|Refusal A refusal with code `eventEnded` for an event that is over.
     */
    public function __invoke(CancelEventRequest $request, Event $eventId): CalendarEvent|Refusal
    {
        $event = $this->book->cancel($eventId, $request->reason());

        return $event instanceof Refusal ? $event : $this->answers->of([$event], Caller::of($request))[0];
    }
}
