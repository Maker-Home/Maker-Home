<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Events;

use App\Http\Requests\Events\SetEventMeetingsRequest;
use App\Http\Resources\Calendar\CalendarEvent;
use App\Models\Events\Event;
use App\Services\Events\EventRanges;
use App\Services\Events\EventReadResources;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Give an event its meetings and its place (docs/design.md EVT-8, EVT-15, EVT-25, EVT-29): one to sixty
 * meetings, an area, online or elsewhere, and a reason, which a published event gives. It is the one writer
 * of an event's times and place. A meeting sent with its id keeps its row. Every meeting holds its area,
 * and one at a time another event holds the area is answered as a double booking, naming that event, and
 * saved only where the caller says to save it anyway; an event moved within its own old time is not in its
 * own way. A published event moved keeps the moment and the reason, which the calendar shows, and announces
 * `event.changed`. With a range, this and following events or all events of its run are moved as one, each by
 * its own distance in days, each as one event is, those that have started, are canceled or hold attendance
 * left as they are.
 *
 * It answers the event as reading it gives it to the caller.
 */
final readonly class SetEventMeetings
{
    /**
     * @param  EventRanges  $ranges  The event, or the range of its run, moved.
     * @param  EventReadResources  $resources  The answer, as reading the event gives it to the caller.
     */
    public function __construct(
        private EventRanges $ranges,
        private EventReadResources $resources,
    ) {}

    /**
     * Set them.
     *
     * @param  SetEventMeetingsRequest  $request  The meetings, the place, the reason and which events.
     * @param  Event  $eventId  The event the path names.
     * @return CalendarEvent|Refusal A refusal: `eventCanceled`; `eventEnded` for an event that is over;
     *                               `invalidArgument` naming `reason` for a published event moved with none;
     *                               `unknownReference` for an area or a meeting not on record;
     *                               `meetingHasAttendance` naming a meeting left out that holds
     *                               attendance; `areaClash`; any of these for another event of the
     *                               range; `invalidArgument` naming `range` for an event of no run, or a range of
     *                               more than 400 events.
     */
    public function __invoke(SetEventMeetingsRequest $request, Event $eventId): CalendarEvent|Refusal
    {
        $event = $this->ranges->schedule($eventId, $request->range(), $request->schedule(), $request->allowDoubleBooking());

        return $event instanceof Refusal ? $event : $this->resources->of([$event], Caller::of($request))[0];
    }
}
