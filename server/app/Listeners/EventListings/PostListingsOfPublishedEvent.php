<?php

declare(strict_types=1);

namespace App\Listeners\EventListings;

use App\Contracts\Hooks\HookListener;
use App\Enums\Catalogue\HookName;
use App\Jobs\EventListings\PostEventListing;
use App\Services\EventListings\EventListingRepository;
use App\Services\Events\EventRepository;
use App\Support\Hooks\HookAnnouncement;
use Illuminate\Contracts\Bus\Dispatcher;

/**
 * Posts an event where it is listed (docs/design.md EVT-13, EVT-38, INT-7, P8): the event listings part's listener on `event.published`: the run's listings are written, one for each place it is posted to, the first time the run is published, and a job is pushed for each. It runs in a worker
 * after the change is committed, as the system, and holds nothing of the event back. A hook delivered twice
 * pushes the jobs twice, and each finds nothing due the second time.
 */
final readonly class PostListingsOfPublishedEvent implements HookListener
{
    /** The hook it listens on. */
    public const HookName HOOK = HookName::EventPublished;

    /**
     * @param  EventRepository  $events  Finds the event.
     * @param  EventListingRepository  $listings  The run's listings.
     * @param  Dispatcher  $jobs  Pushes each listing's job.
     */
    public function __construct(
        private EventRepository $events,
        private EventListingRepository $listings,
        private Dispatcher $jobs,
    ) {}

    /**
     * Write the run's listings and push a job for each.
     *
     * @param  HookAnnouncement  $hook  The hook; its `eventId` is the event's public id.
     */
    #[\Override]
    public function handle(HookAnnouncement $hook): void
    {
        $eventId = $hook->ids['eventId'] ?? null;
        $event = $eventId === null ? null : $this->events->find($eventId);
        if ($event === null || $event->private || $event->published_at === null) {
            return;
        }
        foreach ($this->listings->published($event) as $listing) {
            $this->jobs->dispatch(new PostEventListing($listing->public_id));
        }
    }
}
