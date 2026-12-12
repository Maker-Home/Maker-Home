<?php

declare(strict_types=1);

namespace App\Services\EventListings;

use App\Enums\Catalogue\RefusalCode;
use App\Jobs\EventListings\PostEventListing;
use App\Models\Events\Event;
use App\Support\Api\StandardRefusals;
use App\Support\EventListings\ListingChoice;
use App\Support\Refusal;
use Illuminate\Contracts\Bus\Dispatcher;

/**
 * Where whoever manages an event chose to post it (docs/design.md EVT-13, EVT-38, EVT-15): the choices are
 * sent whole, each destination at most once, and replace every choice before; a destination left out follows its
 * default. An event's options are every destination an event can be posted to now until its run is published, and
 * afterwards the destinations of its run's listings, so a destination taken into use later is no option of it. A repeat
 * is posted with the first event of its run and takes no choice of its own. A new event takes the choices
 * of the event it starts from where it is sent none. A choice that changes on a published run pushes the
 * listing's job, which cancels it where the destination was switched off and posts it afresh where it was
 * switched back on.
 */
final readonly class EventListingChoices
{
    /**
     * @param  EventListingDestinations  $destinations  The destinations an event can be posted to now.
     * @param  EventListingRepository  $repository  The listings, their one writer.
     * @param  Dispatcher  $jobs  Pushes the job of a listing whose choice changed.
     */
    public function __construct(
        private EventListingDestinations $destinations,
        private EventListingRepository $repository,
        private Dispatcher $jobs,
    ) {}

    /**
     * An event read again under its lock, so it is neither published nor changed while its choices are
     * checked and written; to be called in a transaction.
     *
     * @param  Event  $event  The event.
     */
    public function locked(Event $event): Event
    {
        return Event::query()->whereKey($event->id)->lockForUpdate()->firstOrFail();
    }

    /**
     * Why choices cannot be written for an event; null where they can.
     *
     * @param  ?Event  $event  The event, read under its lock; null for a new event.
     * @param  list<ListingChoice>  $choices  The choices sent.
     * @return ?Refusal A refusal: `invalidArgument` naming `listingChoices` for a repeat; `unknownReference` naming
     *                  the choice whose destination is no option of the event.
     */
    public function refusal(?Event $event, array $choices): ?Refusal
    {
        if ($event?->first_of_run_event_id !== null) {
            return StandardRefusals::invalidArgument(['listingChoices' => 'Posted with the first event of its run.'], 'A repeat is posted with the first event of its run.');
        }
        $options = $this->options($event);
        foreach ($choices as $index => $choice) {
            if (! array_key_exists($choice->publisherId, $options)) {
                return new Refusal(RefusalCode::UnknownReference, 'That names nothing on record that is in use.', "listingChoices.{$index}.publisherId names no destination this event can be posted to.", ["listingChoices.{$index}.publisherId" => 'No destination this event can be posted to has that id.']);
            }
        }

        return null;
    }

    /**
     * Write an event's choices, sent whole, in the open transaction, after {@see Refusal()} found none.
     *
     * @param  Event  $event  The event, the first of its run, locked.
     * @param  list<ListingChoice>  $choices  The choices sent.
     */
    public function write(Event $event, array $choices): void
    {
        $wanted = [];
        if ($event->published_at === null) {
            // A choice kept for a destination that is no destination now is taken away with the rest.
            foreach ($this->repository->listingsOf($event) as $listing) {
                $wanted[$listing->plugin_id] = null;
            }
        }
        $options = $this->options($event);
        foreach ($options as $recordId) {
            $wanted[$recordId] = null;
        }
        foreach ($choices as $choice) {
            $wanted[$options[$choice->publisherId]] = $choice->posted;
        }
        foreach ($this->repository->choose($event, $wanted) as $listing) {
            $this->jobs->dispatch(new PostEventListing($listing->public_id));
        }
    }

    /**
     * Give a new event the choices of the event it starts from, its run's for a repeat, for each destination that
     * is still an option, in the open transaction.
     *
     * @param  Event  $event  The new event, a draft.
     * @param  Event  $from  The event it starts from.
     */
    public function copy(Event $event, Event $from): void
    {
        $options = array_flip($this->options($event));
        $wanted = [];
        foreach ($this->repository->listingsOf($from) as $listing) {
            if ($listing->chosen_posted !== null && array_key_exists($listing->plugin_id, $options)) {
                $wanted[$listing->plugin_id] = $listing->chosen_posted;
            }
        }
        $this->repository->choose($event, $wanted);
    }

    /**
     * The destinations that are options of an event, by their id: every destination now until its run is published,
     * and afterwards those of its listings that are destinations still.
     *
     * @param  ?Event  $event  The event; null for a new event.
     * @return array<string, int> Each destination's plugin's row key, by the destination's id.
     */
    private function options(?Event $event): array
    {
        $options = [];
        if ($event !== null && $event->published_at !== null) {
            foreach ($this->repository->listingsOf($event) as $listing) {
                $destination = $this->destinations->ofRecord($listing->plugin_id);
                if ($destination !== null) {
                    $options[$destination->id()->value] = $listing->plugin_id;
                }
            }

            return $options;
        }
        foreach ($this->destinations->all() as $destination) {
            if ($destination->plugin->recordId !== null) {
                $options[$destination->id()->value] = $destination->plugin->recordId;
            }
        }

        return $options;
    }
}
