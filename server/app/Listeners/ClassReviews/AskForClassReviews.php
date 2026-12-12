<?php

declare(strict_types=1);

namespace App\Listeners\ClassReviews;

use App\Contracts\Hooks\HookListener;
use App\Enums\Catalogue\HookName;
use App\Services\ClassReviews\ClassReviews;
use App\Services\Events\EventRepository;
use App\Support\Hooks\HookAnnouncement;

/**
 * Asks the people checked in at a class for a review once its attendance is handed in (docs/design.md
 * EVT-47): the class reviews part's listener on `event.attendanceSubmitted`. It reads the registrations
 * checked in from the event, since the hook carries the event's id alone, and makes one review for each that
 * has none, so a hook delivered twice asks nobody twice. A class whose course does not ask for reviews asks
 * nothing. It runs in a worker, as the system.
 */
final readonly class AskForClassReviews implements HookListener
{
    /** The hook it listens on. */
    public const HookName HOOK = HookName::EventAttendanceSubmitted;

    /**
     * @param  EventRepository  $events  Finds the event.
     * @param  ClassReviews  $reviews  Makes the reviews.
     */
    public function __construct(
        private EventRepository $events,
        private ClassReviews $reviews,
    ) {}

    /**
     * Ask for the reviews of the class.
     *
     * @param  HookAnnouncement  $hook  The hook; its `eventId` is the event's public id.
     */
    #[\Override]
    public function handle(HookAnnouncement $hook): void
    {
        $eventId = $hook->ids['eventId'] ?? null;
        $event = $eventId === null ? null : $this->events->find($eventId);
        if ($event !== null) {
            $this->reviews->askFor($event);
        }
    }
}
