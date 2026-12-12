<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Events;

use App\Http\Resources\Calendar\CalendarEvent;
use App\Models\Events\Event;
use App\Services\Events\EventPictures;
use App\Services\Events\EventReadResources;
use App\Support\Api\Caller;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Remove an event's picture (docs/design.md EVT-38): its file, then its record. Its address is not found
 * from then on. A canceled event's is removed too, so one that should not be shown can be taken down. A
 * change of a published event's picture is posted again where the place shows it. The answer is the event as
 * reading it gives it to the caller, with its new tag.
 */
final readonly class RemoveEventPicture
{
    /**
     * @param  EventPictures  $pictures  Removes the picture.
     * @param  EventReadResources  $resources  The event as reading it gives it to the caller.
     */
    public function __construct(
        private EventPictures $pictures,
        private EventReadResources $resources,
    ) {}

    /**
     * Remove it.
     *
     * @param  Request  $request  The request, which names the caller.
     * @param  Event  $eventId  The event the path names.
     * @return CalendarEvent|Refusal A refusal with code `notFound` where the event has no picture.
     */
    public function __invoke(Request $request, Event $eventId): CalendarEvent|Refusal
    {
        $removed = $this->pictures->remove($eventId);

        return $removed instanceof Refusal ? $removed : $this->resources->of([$eventId->refresh()], Caller::of($request))[0];
    }
}
