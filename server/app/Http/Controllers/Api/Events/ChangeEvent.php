<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Events;

use App\Http\Requests\Events\ChangeEventRequest;
use App\Http\Resources\Events\ManagedEvent;
use App\Models\Events\Event;
use App\Services\Events\EventAnswers;
use App\Services\Events\EventAudiences;
use App\Services\Events\EventBook;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Change an event's facts (docs/design.md EVT-1, EVT-5, EVT-8, EVT-12, EVT-28, EVT-29): everything but its
 * times and its place, which setEventMeetings changes. Only what is sent changes. A published event is
 * never made private, and a canceled one changes no more. A change to a published event announces
 * `event.changed` with the fields that changed.
 */
final readonly class ChangeEvent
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
     * Change it.
     *
     * @param  ChangeEventRequest  $request  What changes.
     * @param  Event  $eventId  The event the path names.
     * @return ManagedEvent|Refusal A refusal: `eventCanceled`; `privateNotPublished` naming `audience`;
     *                              `unknownReference`, `currencyRefused`, `ageBandUnknown` or `malformed`
     *                              naming the fact at fault.
     */
    public function __invoke(ChangeEventRequest $request, Event $eventId): ManagedEvent|Refusal
    {
        $event = $this->book->change($eventId, $request->facts());

        return $event instanceof Refusal ? $event : $this->answers->managed([$event], $this->audiences->viewerOf(Caller::of($request)))[0];
    }
}
