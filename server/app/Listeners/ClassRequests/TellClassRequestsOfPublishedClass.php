<?php

declare(strict_types=1);

namespace App\Listeners\ClassRequests;

use App\Contracts\Hooks\HookListener;
use App\Enums\Catalogue\HookName;
use App\Services\ClassRequests\ClassRequests;
use App\Services\Events\EventRepository;
use App\Support\Hooks\HookAnnouncement;

/**
 * Tells first the people who asked for a course when a class of it is published (docs/design.md EVT-17,
 * D150): the class requests part's listener on `event.published`. Each open request for the course ends
 * as scheduled and its person is sent their notice at once, ahead of every listing. A general event, a
 * private one and a class that is not coming end nothing. It runs in a worker, as the system; a request
 * ended already is not ended again, so a hook delivered twice tells each person once.
 */
final readonly class TellClassRequestsOfPublishedClass implements HookListener
{
    /** The hook it listens on. */
    public const HookName HOOK = HookName::EventPublished;

    /**
     * @param  EventRepository  $events  Finds the class.
     * @param  ClassRequests  $requests  Ends each request.
     */
    public function __construct(
        private EventRepository $events,
        private ClassRequests $requests,
    ) {}

    /**
     * End the course's open requests and tell each person.
     *
     * @param  HookAnnouncement  $hook  The hook; its `eventId` is the class's public id.
     */
    #[\Override]
    public function handle(HookAnnouncement $hook): void
    {
        $eventId = $hook->ids['eventId'] ?? null;
        $event = $eventId === null ? null : $this->events->find($eventId);
        if ($event === null || $event->course_id === null) {
            return;
        }
        $this->requests->scheduled($event);
    }
}
