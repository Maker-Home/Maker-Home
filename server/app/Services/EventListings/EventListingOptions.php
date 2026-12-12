<?php

declare(strict_types=1);

namespace App\Services\EventListings;

use App\Enums\Events\EventType;
use App\Models\EventListings\EventListing;
use App\Models\Events\Event;
use App\Support\EventListings\EventListingDestination;

/**
 * Whether an event is posted to a destination (docs/design.md EVT-13, EVT-38): the one answer to it. A repeat is
 * posted as its run is, by the first event of the run. What whoever manages the event chose for the destination
 * stands where it is set; otherwise the destination's default for the event's type, a class or a general event;
 * otherwise it is posted. Publishing writes what is in force then onto each listing of the run, so a later
 * change of a default leaves an event already published as it is.
 */
final readonly class EventListingOptions
{
    /**
     * @param  EventPublisherDefaultRepository  $defaults  Each destination's default by type of event.
     */
    public function __construct(private EventPublisherDefaultRepository $defaults) {}

    /**
     * Whether the event is posted to the destination.
     *
     * @param  Event  $event  The event, or any event of its run.
     * @param  EventListingDestination  $destination  The destination.
     */
    public function postsTo(Event $event, EventListingDestination $destination): bool
    {
        return $destination->plugin->recordId === null || $this->postsAt($event, $destination->plugin->recordId);
    }

    /**
     * Whether the event is posted to the destination a plugin's row key names, whatever the plugin's state.
     *
     * @param  Event  $event  The event, or any event of its run.
     * @param  int  $pluginRecordId  The destination's plugin's row key.
     */
    public function postsAt(Event $event, int $pluginRecordId): bool
    {
        $chosen = EventListing::query()
            ->where('event_id', $event->first_of_run_event_id ?? $event->id)
            ->where('plugin_id', $pluginRecordId)
            ->value('chosen_posted');

        return is_bool($chosen) ? $chosen : $this->defaults->posts($pluginRecordId, self::typeOf($event));
    }

    /**
     * The type of an event: a class where it names a course, else a general event (EVT-1).
     *
     * @param  Event  $event  The event.
     */
    public static function typeOf(Event $event): EventType
    {
        return $event->course_id === null ? EventType::GeneralEvent : EventType::ClassOfCourse;
    }
}
