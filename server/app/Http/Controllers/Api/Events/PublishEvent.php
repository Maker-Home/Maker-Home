<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Events;

use App\Http\Resources\Calendar\CalendarEvent;
use App\Models\Events\Event;
use App\Services\Events\EventReadResources;
use App\Services\Events\EventRepository;
use App\Support\Api\Caller;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Publish an event (docs/design.md EVT-1, EVT-2): it is then on the calendar, and `event.published` is
 * announced. It needs a meeting that has not ended, a place and, where a person registers here, a member's
 * price and, unless it is for members, a nonmember's. A private event is never published. One published
 * already is answered as it stands and announces nothing; a published event is never taken back, but
 * canceled.
 *
 * It answers the event as reading it gives it to the caller.
 */
final readonly class PublishEvent
{
    /**
     * @param  EventRepository  $repository  The events.
     * @param  EventReadResources  $resources  The answer, as reading the event gives it to the caller.
     */
    public function __construct(
        private EventRepository $repository,
        private EventReadResources $resources,
    ) {}

    /**
     * Publish it.
     *
     * @param  Request  $request  The request, which names the caller.
     * @param  Event  $eventId  The event the path names.
     * @return CalendarEvent|Refusal A refusal: `eventCanceled`; `privateNotPublished`; `eventEnded`;
     *                               `eventIncomplete` naming each thing missing.
     */
    public function __invoke(Request $request, Event $eventId): CalendarEvent|Refusal
    {
        $event = $this->repository->publish($eventId);

        return $event instanceof Refusal ? $event : $this->resources->of([$event], Caller::of($request))[0];
    }
}
