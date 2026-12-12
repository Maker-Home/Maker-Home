<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Events;

use App\Http\Requests\Events\SetEventLinksRequest;
use App\Http\Resources\Calendar\CalendarEvent;
use App\Models\Events\Event;
use App\Services\Events\EventRanges;
use App\Services\Events\EventReadResources;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Set the links an event lists of its own (docs/design.md EVT-11, EVT-15): an instructor's slides, a video, each
 * a title and a web address, twenty at most, sent whole, so one call adds, edits, removes and orders them. Whoever
 * manages events sets them, and so does an instructor of the event, for that event alone, while their powers over
 * it last; a key given the permission does too. They are the class's: they stay when its instructors change, and
 * a repeat takes them. Nothing fetches an address, and nothing is announced; each change is in the audit trail.
 * With a range, the links are set on this and following events or all events of its run as one (EVT-15),
 * replacing each one's, those that have started, are canceled or hold attendance left as they are; the
 * permission is asked of each event, and one refusal for any of them sets none.
 *
 * They are given to the people registered for the event, the guardian of a registrant under 18, its
 * instructors and whoever reads every event, and never to anybody else. It answers the event as reading it
 * gives it to the caller.
 */
final readonly class SetEventLinks
{
    /**
     * @param  EventRanges  $ranges  The event, or the range of its run, set.
     * @param  EventReadResources  $resources  The answer, as reading the event gives it to the caller.
     */
    public function __construct(
        private EventRanges $ranges,
        private EventReadResources $resources,
    ) {}

    /**
     * Set them.
     *
     * @param  SetEventLinksRequest  $request  The links, whole, and which events.
     * @param  Event  $eventId  The event the path names.
     * @return CalendarEvent|Refusal A refusal: `permissionMissing` for an event of the range whose links the
     *                               caller may not set; `eventCanceled`; `invalidArgument` naming `range` for an event
     *                               of no run, or a range of more than 400 events.
     */
    public function __invoke(SetEventLinksRequest $request, Event $eventId): CalendarEvent|Refusal
    {
        $caller = Caller::of($request);
        $set = $this->ranges->setLinks($eventId, $request->range(), $request->links(), $caller);

        return $set instanceof Refusal ? $set : $this->resources->of([$set], $caller)[0];
    }
}
