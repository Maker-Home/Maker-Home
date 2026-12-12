<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Events;

use App\Http\Requests\Events\RepeatEventRequest;
use App\Http\Resources\Events\RepeatedEvents;
use App\Models\Events\Event;
use App\Services\Events\EventReadResources;
use App\Services\Events\EventRepeats;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Repeat an event as one act (docs/design.md EVT-15) by a recurrence in the calendar standard's terms, daily,
 * weekly on chosen weekdays, monthly by date or by weekday, or yearly, every so many of them, ending after a
 * count or on a day, at most 366 events, or never, when the events within a number of days of today are made
 * and a daily job makes each next one, on the organization's calendar at the same time of day. The rule is
 * kept on the run's first event. An event in no run starts one, and the last event of a run that is not
 * canceled extends it and replaces its rule, unless that rule never ends; any other event of a run is not repeated. Each repeat is an event of its own, in the state of the one repeated, naming the first event
 * of its run, taught by those who teach it. Every repeat holds the area, and one clash makes none of them
 * unless the caller says to save the double booking anyway. A published class repeats only while somebody
 * teaches it (EVT-18). The idempotency key is required, so a repeat sent twice makes one set.
 *
 * It answers the events made, each as reading it gives it to the caller.
 */
final readonly class RepeatEvent
{
    /**
     * @param  EventRepeats  $repeats  Makes the repeats.
     * @param  EventReadResources  $resources  The answer, as reading the event gives it to the caller.
     */
    public function __construct(
        private EventRepeats $repeats,
        private EventReadResources $resources,
    ) {}

    /**
     * Repeat it.
     *
     * @param  RepeatEventRequest  $request  The recurrence.
     * @param  Event  $eventId  The event the path names.
     * @return RepeatedEvents|Refusal A refusal: `eventCanceled`; `eventIncomplete` for an event with no
     *                                meeting, or a published class nobody teaches; `unknownReference` for an area, a category or a course
     *                                retired since; `invalidArgument` naming the part of `recurrence` that does not
     *                                fit the event or would make more than 366 events, or `recurrence` for an
     *                                event with a later event in its run or of a run that never ends; `areaClash` naming `recurrence`; `unavailable`
     *                                where the event's picture, which each repeat begins with a copy of,
     *                                cannot be read or kept now.
     */
    public function __invoke(RepeatEventRequest $request, Event $eventId): RepeatedEvents|Refusal
    {
        $made = $this->repeats->repeat($eventId, $request->frequency(), $request->repeatInterval(), $request->byDay(), $request->byMonthDay(), $request->eventCount(), $request->endDay(), $request->allowDoubleBooking());

        return $made instanceof Refusal ? $made : new RepeatedEvents($this->resources->of($made, Caller::of($request)));
    }
}
