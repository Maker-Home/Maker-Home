<?php

declare(strict_types=1);

namespace App\Listeners\ClassRequests;

use App\Contracts\Hooks\HookListener;
use App\Enums\Catalogue\HookName;
use App\Services\ClassRequests\ClassRequests;
use App\Services\Events\EventRepository;
use App\Support\Hooks\HookAnnouncement;

/**
 * Opens again the class requests a class's publishing ended, when that class is canceled (docs/design.md
 * EVT-17): the class requests part's listener on `event.canceled`. A request whose person has asked for
 * the course again since is left as it is. It runs in a worker, as the system; a request open already is
 * not touched, so a hook delivered twice opens each once.
 */
final readonly class ReopenClassRequestsOfCanceledClass implements HookListener
{
    /** The hook it listens on. */
    public const HookName HOOK = HookName::EventCanceled;

    /**
     * @param  EventRepository  $events  Finds the class.
     * @param  ClassRequests  $requests  Opens each request again.
     */
    public function __construct(
        private EventRepository $events,
        private ClassRequests $requests,
    ) {}

    /**
     * Open the requests again.
     *
     * @param  HookAnnouncement  $hook  The hook; its `eventId` is the class's public id.
     */
    #[\Override]
    public function handle(HookAnnouncement $hook): void
    {
        $eventId = $hook->ids['eventId'] ?? null;
        $event = $eventId === null ? null : $this->events->find($eventId);
        if ($event === null || $event->canceled_at === null || $event->course_id === null) {
            return;
        }
        $this->requests->reopen($event);
    }
}
