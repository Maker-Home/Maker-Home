<?php

declare(strict_types=1);

namespace App\Services\EventListings;

use App\Models\EventListings\EventListing;
use App\Models\Events\Event;
use App\Support\EventListings\EventListingPlace;

/**
 * Whether an event is posted to a place (docs/design.md EVT-13, EVT-38): the one answer to it. A repeat is
 * posted as its run is, by the first event of the run. What whoever manages the event chose for the place
 * stands where it is set; otherwise it is posted.
 */
final readonly class EventListingOptions
{
    /**
     * Whether the event is posted to the place.
     *
     * @param  Event  $event  The event, or any event of its run.
     * @param  EventListingPlace  $place  The place.
     */
    public function postsTo(Event $event, EventListingPlace $place): bool
    {
        $chosen = $place->plugin->recordId === null ? null : EventListing::query()
            ->where('event_id', $event->first_of_run_event_id ?? $event->id)
            ->where('plugin_id', $place->plugin->recordId)
            ->value('chosen_posted');

        return is_bool($chosen) ? $chosen : true;
    }
}
