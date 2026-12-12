<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Events;

use App\Http\Requests\Events\CancelEventRequest;
use App\Http\Resources\Calendar\CalendarEvent;
use App\Models\Events\Event;
use App\Services\Events\EventRanges;
use App\Services\Events\EventReadResources;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Cancel an event, with a reason (docs/design.md EVT-8, EVT-15): it frees its area, a published one stays on
 * the calendar, marked canceled with the reason, until it is over, and `event.canceled` is announced for a
 * published one, whose listener cancels and refunds each registration and tells each person, in the worker.
 * One canceled already is answered as it stands. With a range, this and following events or all events of its
 * run are canceled as one, each as one event is, those that have started, are canceled or hold attendance
 * left as they are, and the run's recurrence ends there.
 *
 * It answers the event as reading it gives it to the caller.
 */
final readonly class CancelEvent
{
    /**
     * @param  EventRanges  $ranges  The event, or the range of its run, canceled.
     * @param  EventReadResources  $resources  The answer, as reading the event gives it to the caller.
     */
    public function __construct(
        private EventRanges $ranges,
        private EventReadResources $resources,
    ) {}

    /**
     * Cancel it.
     *
     * @param  CancelEventRequest  $request  Why, and which events.
     * @param  Event  $eventId  The event the path names.
     * @return CalendarEvent|Refusal A refusal: `eventEnded` for an event that is over, canceled alone;
     *                               `invalidArgument` naming `range` for an event of no run, or a range of more
     *                               than 400 events.
     */
    public function __invoke(CancelEventRequest $request, Event $eventId): CalendarEvent|Refusal
    {
        $event = $this->ranges->cancel($eventId, $request->range(), $request->reason());

        return $event instanceof Refusal ? $event : $this->resources->of([$event], Caller::of($request))[0];
    }
}
