<?php

declare(strict_types=1);

namespace App\Services\EventListings;

use App\Enums\EventListings\EventListingStatus;
use App\Http\Resources\EventListings\EventListing as EventListingResource;
use App\Http\Resources\EventListings\PreparedEventListing;
use App\Http\Resources\Reference;
use App\Models\Events\Event;
use App\Models\Integrations\PluginRecord;
use App\Models\People\Person;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Support\EventListings\EventListingView;

/**
 * The answers of event listings (docs/design.md EVT-13, EVT-38, EVT-15): each with its destination, whether the
 * event is posted there, where it stands and what is due now, who marked it posted, and what to post by
 * hand while it waits for a person. A destination whose plugin's folder is gone is named as its record names it.
 *
 * An event's listings are one for each destination it has: until its run is published every destination an event can
 * be posted to now, each not posted yet and saying whether it would be; once published the listings of
 * its run. A repeat answers its run's. All are in the order of the destinations' names.
 */
final readonly class EventListingResources
{
    /**
     * @param  IntegrationKeyService  $keys  The id of a key that marked one posted.
     * @param  EventListingRepository  $repository  The listings of a run, each as it stands.
     * @param  EventListingDestinations  $destinations  The destinations an event can be posted to now.
     * @param  EventListingOptions  $options  Whether an event is posted to each.
     */
    public function __construct(
        private IntegrationKeyService $keys,
        private EventListingRepository $repository,
        private EventListingDestinations $destinations,
        private EventListingOptions $options,
    ) {}

    /**
     * The answer for a listing as it stands.
     *
     * @param  EventListingView  $view  The listing.
     *
     * @throws \LogicException When the listing names a plugin that is not on record.
     */
    public function of(EventListingView $view): EventListingResource
    {
        $listing = $view->listing;
        if ($view->destination !== null) {
            $publisher = Reference::of($view->destination);
        } else {
            $record = PluginRecord::query()->whereKey($listing->plugin_id)->first() ?? throw new \LogicException('A listing names a plugin on record.');
            $publisher = Reference::byId($record->publicId(), $record->name);
        }
        $person = $listing->posted_by_person_id === null ? null : Person::query()->whereKey($listing->posted_by_person_id)->first();
        $keyId = $this->keys->referenceOf($listing->posted_by_integration_key_id);

        return new EventListingResource(
            $publisher,
            $this->options->postsAt($view->run->head, $listing->plugin_id),
            $view->status,
            $view->due,
            $listing->url,
            $listing->posted_at,
            $person instanceof Person ? Reference::of($person) : null,
            $keyId,
            $listing->failure,
            $view->waits() && $view->prepared !== null ? PreparedEventListing::of($view->prepared) : null,
        );
    }

    /**
     * The listings of each event, each event's run's for a repeat, worked out once for each run.
     *
     * @param  list<Event>  $events  The events.
     * @return array<int, list<EventListingResource>> By the event's row key.
     */
    public function ofEvents(array $events): array
    {
        $runs = [];
        $resources = [];
        foreach ($events as $event) {
            $headKey = $event->first_of_run_event_id ?? $event->id;
            if (! array_key_exists($headKey, $runs)) {
                $head = $headKey === $event->id ? $event : (Event::query()->whereKey($headKey)->first() ?? $event);
                $runs[$headKey] = $this->ofRun($head);
            }
            $resources[$event->id] = $runs[$headKey];
        }

        return $resources;
    }

    /**
     * The listings of a run, by its first event.
     *
     * @param  Event  $head  The first event of the run.
     * @return list<EventListingResource> In the order of the destinations' names.
     */
    private function ofRun(Event $head): array
    {
        $resources = [];
        if ($head->published_at !== null) {
            foreach ($this->repository->listingsOf($head) as $listing) {
                $resources[] = $this->of($this->repository->viewOf($listing));
            }
        } else {
            foreach ($this->destinations->all() as $destination) {
                $resources[] = new EventListingResource(Reference::of($destination), $this->options->postsTo($head, $destination), EventListingStatus::NotPosted, null, null, null, null, null, null, null);
            }
        }
        usort($resources, static fn (EventListingResource $one, EventListingResource $other): int => strcmp($one->publisher->name, $other->publisher->name));

        return $resources;
    }
}
