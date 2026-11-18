<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Events;

use App\Http\Requests\Events\SetEventMeetingsRequest;
use App\Http\Resources\Events\ManagedEvent;
use App\Models\Events\Event;
use App\Services\Events\EventAnswers;
use App\Services\Events\EventAudiences;
use App\Services\Events\EventBook;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Give an event its meetings and its place (docs/design.md EVT-8, EVT-15, EVT-25, EVT-29): one to sixty
 * meetings, an area, online or elsewhere, and a reason, which a published event gives. It is the one writer
 * of an event's times and place. A meeting sent with its id keeps its row. Every meeting holds its area,
 * and one at a time another event holds the area is answered as a double booking, naming that event, and
 * saved only where the caller says to save it anyway; an event moved within its own old time is not in its
 * own way. A published event moved keeps the moment and the reason, which the calendar shows, and announces
 * `event.changed`.
 */
final readonly class SetEventMeetings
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
     * Set them.
     *
     * @param  SetEventMeetingsRequest  $request  The meetings, the place and the reason.
     * @param  Event  $eventId  The event the path names.
     * @return ManagedEvent|Refusal A refusal: `eventCanceled`; `eventEnded` for an event that is over;
     *                              `malformed` naming `reason` for a published event moved with none;
     *                              `unknownReference` for an area or a meeting not on record;
     *                              `meetingHasAttendance` naming a meeting left out that holds
     *                              attendance; `areaClash`.
     */
    public function __invoke(SetEventMeetingsRequest $request, Event $eventId): ManagedEvent|Refusal
    {
        $event = $this->book->schedule($eventId, $request->schedule(), $request->allowDoubleBooking());

        return $event instanceof Refusal ? $event : $this->answers->managed([$event], $this->audiences->viewerOf(Caller::of($request)))[0];
    }
}
