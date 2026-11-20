<?php

declare(strict_types=1);

namespace App\Services\EventListings;

use App\Enums\EventListings\EventListingStatus;
use App\Http\Resources\EventListings\EventListing as EventListingAnswer;
use App\Http\Resources\EventListings\EventPublisherSummary;
use App\Http\Resources\EventListings\PreparedEventListing;
use App\Http\Resources\Roles\PersonSummary;
use App\Models\Events\Event;
use App\Models\Integrations\PluginRecord;
use App\Models\People\Person;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Support\EventListings\EventListingView;

/**
 * The answers of event listings (docs/design.md EVT-13, EVT-38, EVT-15): each with its place, whether the
 * event is posted there, where it stands and what is due now, who marked it posted, and what to post by
 * hand while it waits for a person. A place whose plugin's folder is gone is named as its record names it.
 *
 * An event's listings are one for each place it has: until its run is published every place an event can
 * be posted to now, each not posted yet and saying whether it would be; once published the listings of
 * its run. A repeat answers its run's. All are in the order of the places' names.
 */
final readonly class EventListingAnswers
{
    /**
     * @param  IntegrationKeyService  $keys  The id of a key that marked one posted.
     * @param  EventListingBook  $book  The listings of a run, each as it stands.
     * @param  EventListingPlaces  $places  The places an event can be posted to now.
     * @param  EventListingOptions  $options  Whether an event is posted to each.
     */
    public function __construct(
        private IntegrationKeyService $keys,
        private EventListingBook $book,
        private EventListingPlaces $places,
        private EventListingOptions $options,
    ) {}

    /**
     * The answer for a listing as it stands.
     *
     * @param  EventListingView  $view  The listing.
     *
     * @throws \LogicException When the listing names a plugin that is not on record.
     */
    public function of(EventListingView $view): EventListingAnswer
    {
        $listing = $view->listing;
        if ($view->place !== null) {
            $publisher = EventPublisherSummary::of($view->place);
        } else {
            $record = PluginRecord::query()->whereKey($listing->plugin_id)->first() ?? throw new \LogicException('A listing names a plugin on record.');
            $publisher = new EventPublisherSummary($record->publicId(), $record->name);
        }
        $person = $listing->posted_by_person_id === null ? null : Person::query()->whereKey($listing->posted_by_person_id)->first();
        $keyId = $this->keys->publicIdOf($listing->posted_by_integration_key_id);

        return new EventListingAnswer(
            $publisher,
            $this->options->postsAt($view->run->head, $listing->plugin_id),
            $view->status,
            $view->due,
            $listing->address,
            $listing->posted_at,
            $person instanceof Person ? PersonSummary::of($person) : null,
            $keyId,
            $listing->failure,
            $view->waits() && $view->prepared !== null ? PreparedEventListing::of($view->prepared) : null,
        );
    }

    /**
     * The listings of each event, each event's run's for a repeat, worked out once for each run.
     *
     * @param  list<Event>  $events  The events.
     * @return array<int, list<EventListingAnswer>> By the event's row key.
     */
    public function ofEvents(array $events): array
    {
        $runs = [];
        $answers = [];
        foreach ($events as $event) {
            $headKey = $event->first_of_run_event_id ?? $event->id;
            if (! array_key_exists($headKey, $runs)) {
                $head = $headKey === $event->id ? $event : (Event::query()->whereKey($headKey)->first() ?? $event);
                $runs[$headKey] = $this->ofRun($head);
            }
            $answers[$event->id] = $runs[$headKey];
        }

        return $answers;
    }

    /**
     * The listings of a run, by its first event.
     *
     * @param  Event  $head  The first event of the run.
     * @return list<EventListingAnswer> In the order of the places' names.
     */
    private function ofRun(Event $head): array
    {
        $answers = [];
        if ($head->published_at !== null) {
            foreach ($this->book->listingsOf($head) as $listing) {
                $answers[] = $this->of($this->book->viewOf($listing));
            }
        } else {
            foreach ($this->places->all() as $place) {
                $answers[] = new EventListingAnswer(EventPublisherSummary::of($place), $this->options->postsTo($head, $place), EventListingStatus::NotPosted, null, null, null, null, null, null, null);
            }
        }
        usort($answers, static fn (EventListingAnswer $one, EventListingAnswer $other): int => strcmp($one->publisher->name, $other->publisher->name));

        return $answers;
    }
}
