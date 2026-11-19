<?php

declare(strict_types=1);

namespace App\Services\EventListings;

use App\Contracts\Capabilities\PostedEventListing;
use App\Contracts\NamedLock;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\EventListings\EventListingDue;
use App\Enums\EventListings\EventListingStatus;
use App\Enums\Events\EventState;
use App\Enums\Integrations\PluginWork;
use App\Models\EventListings\EventListing;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Services\Events\EventBook;
use App\Services\Events\EventDays;
use App\Services\IntegrationKeys\KeyColumns;
use App\Support\ActedBy;
use App\Support\EventListings\EventListingPlace;
use App\Support\EventListings\EventListingView;
use App\Support\EventListings\ListingNotPostedYet;
use App\Support\EventListings\ListingRun;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;

/**
 * The listings of events at the places they are posted to (docs/design.md EVT-13, EVT-38, EVT-15, P6):
 * the one writer of `event_listings`, and the one reader of where each stands.
 *
 * A run of repeats has one listing at a place, its first event's, and what happens to any event of the run
 * changes it. The rows are written when the run is first published, one for each place it is posted to
 * then, so a place taken into use later is no place of it. What is due is worked out from the row, the run
 * and what the listing says now: a post where nothing was posted; a change where what was posted differs;
 * a cancel where something was posted and the run is canceled, or the place is switched off for it.
 * Nothing is due of a run that is over, of a plugin that takes no work on what it has, and no new post of
 * one closing down (INT-15). A listing waits for a person where something is due and its place takes it
 * only by hand.
 */
final readonly class EventListingBook
{
    /** The start of the name of the lock a listing is worked under, before its public id. */
    public const string LOCK = 'eventListing.';

    /** How long a change waits for a run of the listing's job to let go. */
    private const float LOCK_WAIT_SECONDS = 10.0;

    /**
     * @param  EventBook  $events  The events of a run and their meetings.
     * @param  EventDays  $days  The time now.
     * @param  EventListingPlaces  $places  The places.
     * @param  EventListingOptions  $options  Whether an event is posted to a place.
     * @param  EventListingContent  $content  What a listing says now.
     * @param  KeyColumns  $keyColumns  Who marked a listing posted.
     * @param  NamedLock  $locks  The lock a listing is worked under.
     * @param  ConnectionInterface  $database  The transaction a mark is made in.
     */
    public function __construct(
        private EventBook $events,
        private EventDays $days,
        private EventListingPlaces $places,
        private EventListingOptions $options,
        private EventListingContent $content,
        private KeyColumns $keyColumns,
        private NamedLock $locks,
        private ConnectionInterface $database,
    ) {}

    /**
     * The run an event is of, as its listing sees it.
     *
     * @param  Event  $event  The event, or any event of its run.
     *
     * @throws \LogicException When a repeat names a first event that is not on record.
     */
    public function runOf(Event $event): ListingRun
    {
        $headKey = $event->first_of_run_event_id ?? $event->id;
        $events = array_values(Event::query()->where('id', $headKey)->orWhere('first_of_run_event_id', $headKey)->orderBy('id')->get()->all());
        $head = null;
        foreach ($events as $each) {
            $head = $each->id === $headKey ? $each : $head;
        }
        if (! $head instanceof Event) {
            throw new \LogicException('A repeat names the first event of its run, which is on record.');
        }
        $meetings = $this->events->meetingsOf($events);
        $starts = [];
        $published = [];
        $standing = [];
        foreach ($events as $each) {
            $own = $meetings[$each->id] ?? [];
            $starts[$each->id] = $own === [] ? null : min(array_map(static fn (EventMeeting $meeting): int => $meeting->starts_at->getTimestamp(), $own));
            if ($each->published_at !== null && ! $each->private) {
                $published = [...$published, ...$own];
            }
            if ($each->state() === EventState::Published) {
                $standing[] = $each;
            }
        }
        usort($standing, static fn (Event $one, Event $other): int => [$starts[$one->id] ?? PHP_INT_MAX, $one->id] <=> [$starts[$other->id] ?? PHP_INT_MAX, $other->id]);

        return new ListingRun($head, $standing, $published !== [] && $this->events->isOver($published), count($events) > 1);
    }

    /**
     * Write the rows of a run that was published: one for each place it is posted to now, at the first
     * event of the run. A repeat published while the first event of its run is published adds none, since
     * the run's places were fixed when it was published. A row already there is kept.
     *
     * @param  Event  $event  The event published.
     * @return list<EventListing> The run's listings, every one.
     *
     * @throws ListingNotPostedYet When another run holds the run's listings past the wait: the listener is tried again.
     */
    public function published(Event $event): array
    {
        $run = $this->runOf($event);
        $head = $run->head;
        if ($event->id !== $head->id && $head->state() === EventState::Published) {
            return $this->listingsOf($head);
        }

        return $this->database->transaction(function () use ($head): array {
            if (! $this->locks->takeForTransaction(self::LOCK.'run.'.$head->id, self::LOCK_WAIT_SECONDS, $this->database)) {
                throw new ListingNotPostedYet('Another run is writing the listings of this run.');
            }
            foreach ($this->places->all() as $place) {
                $recordId = $place->plugin->recordId;
                if ($recordId === null || ! $this->options->postsTo($head, $place)) {
                    continue;
                }
                $listing = EventListing::query()->where('event_id', $head->id)->where('plugin_id', $recordId)->first();
                if ($listing === null) {
                    (new EventListing(['event_id' => $head->id, 'plugin_id' => $recordId, 'by_hand' => false, 'round' => 1]))->save();
                }
            }

            return $this->listingsOf($head);
        });
    }

    /**
     * The listings of a run, by its first event.
     *
     * @param  Event  $event  The event, or any event of its run.
     * @return list<EventListing> In the order they were written.
     */
    public function listingsOf(Event $event): array
    {
        return array_values(EventListing::query()->where('event_id', $event->first_of_run_event_id ?? $event->id)->orderBy('id')->get()->all());
    }

    /**
     * A listing by its public id; null for none.
     *
     * @param  string  $publicId  The id.
     */
    public function find(string $publicId): ?EventListing
    {
        return EventListing::query()->where('public_id', $publicId)->first();
    }

    /**
     * The listing of an event's run at a place, by the place's id; null where the run has none there.
     *
     * @param  Event  $event  The event, or any event of its run.
     * @param  string  $placeId  The place's plugin's public id.
     */
    public function atPlace(Event $event, string $placeId): ?EventListing
    {
        foreach ($this->listingsOf($event) as $listing) {
            if ($this->places->ofRecord($listing->plugin_id)?->id()->value === $placeId) {
                return $listing;
            }
        }

        return null;
    }

    /**
     * The listings that may wait for a person: those whose place takes them only by hand.
     *
     * @return list<EventListingView> Those that wait, the oldest first.
     */
    public function waiting(): array
    {
        $views = [];
        foreach (EventListing::query()->where('by_hand', true)->whereNull('canceled_at')->orderBy('updated_at')->orderBy('id')->get() as $listing) {
            $view = $this->viewOf($listing);
            if ($view->waits()) {
                $views[] = $view;
            }
        }

        return $views;
    }

    /**
     * A listing as it stands now.
     *
     * @param  EventListing  $listing  The row.
     *
     * @throws \LogicException When it names an event that is not on record.
     */
    public function viewOf(EventListing $listing): EventListingView
    {
        $event = Event::query()->whereKey($listing->event_id)->first() ?? throw new \LogicException('A listing names an event on record.');
        $run = $this->runOf($event);
        $place = $this->places->ofRecord($listing->plugin_id);
        $prepared = $this->content->of($run);
        $digest = $place === null || $prepared === null ? null : $this->content->digestAt($place, $prepared);
        $due = $place === null ? null : $this->dueOf($listing, $run, $digest, $place);

        return new EventListingView($listing, $place, $run, $prepared, $digest, $due, self::statusOf($listing, $due));
    }

    /**
     * What a listing needs at its place now; null for nothing.
     *
     * @param  EventListing  $listing  The row.
     * @param  ListingRun  $run  The event's run.
     * @param  ?string  $digest  The digest of what the place would show now; null while it cannot be said.
     * @param  EventListingPlace  $place  Its place.
     */
    private function dueOf(EventListing $listing, ListingRun $run, ?string $digest, EventListingPlace $place): ?EventListingDue
    {
        if ($listing->canceled_at !== null || $run->over || ! PluginWork::Ongoing->allowedIn($place->plugin->state)) {
            return null;
        }
        if ($run->canceled() || ! $this->options->postsTo($run->head, $place)) {
            return $listing->posted_at === null ? null : EventListingDue::Cancel;
        }
        if ($listing->posted_digest === null) {
            return PluginWork::New->allowedIn($place->plugin->state) ? EventListingDue::Post : null;
        }

        return $digest !== null && $digest !== $listing->posted_digest ? EventListingDue::Change : null;
    }

    /**
     * Where a listing stands, from its row and what is due.
     *
     * @param  EventListing  $listing  The row.
     * @param  ?EventListingDue  $due  What is due.
     */
    private static function statusOf(EventListing $listing, ?EventListingDue $due): EventListingStatus
    {
        return match (true) {
            $listing->canceled_at !== null => EventListingStatus::Canceled,
            $due === null => $listing->posted_at === null ? EventListingStatus::NotPosted : EventListingStatus::Posted,
            $listing->by_hand => EventListingStatus::Waiting,
            $listing->failure !== null => EventListingStatus::Failed,
            default => EventListingStatus::Pending,
        };
    }

    /**
     * Record that the place now says what the listing says, after a call that went through: a post, with
     * the place's id for it and its address there, a change, or a cancel. The system posted it, so it names
     * nobody, and it no longer waits for a person. The row is read again under its lock first: where a
     * person or a key marked it posted while the call was out, their marking stands, and only what the
     * place answered for a post is kept beside it.
     *
     * @param  EventListing  $listing  The row, as it was read before the call.
     * @param  EventListingDue  $done  What was done.
     * @param  string  $digest  The digest of what the place was sent.
     * @param  ?PostedEventListing  $posted  What a publisher answered for a post; null for anything else.
     */
    public function sent(EventListing $listing, EventListingDue $done, string $digest, ?PostedEventListing $posted): void
    {
        $this->database->transaction(function () use ($listing, $done, $digest, $posted): void {
            $fresh = EventListing::query()->whereKey($listing->id)->lockForUpdate()->firstOrFail();
            $marked = ($fresh->posted_by_person_id !== null || $fresh->posted_by_integration_key_id !== null)
                && $fresh->posted_at?->format('Y-m-d H:i:s.u') !== $listing->posted_at?->format('Y-m-d H:i:s.u');
            if (! $marked) {
                $this->writeSent($fresh, $done, $digest, $posted);
                $listing->setRawAttributes($fresh->getAttributes(), true);

                return;
            }
            if ($posted !== null) {
                $fresh->outside_reference = $posted->outsideId;
                $fresh->address ??= $posted->address;
                $fresh->save();
            }
            $listing->setRawAttributes($fresh->getAttributes(), true);
        });
    }

    /**
     * Write what {@see sent()} records, in its transaction.
     *
     * @param  EventListing  $listing  The row.
     * @param  EventListingDue  $done  What was done.
     * @param  string  $digest  The digest of what the place was sent.
     * @param  ?PostedEventListing  $posted  What a publisher answered for a post; null for anything else.
     */
    private function writeSent(EventListing $listing, EventListingDue $done, string $digest, ?PostedEventListing $posted): void
    {
        $listing->fill([
            'posted_digest' => $digest,
            'posted_at' => CarbonImmutable::instance($this->days->now()),
            ...$this->keyColumns->columns(ActedBy::system(), 'event_listings', 'posted'),
            'by_hand' => false,
            'failure' => null,
        ]);
        if ($posted !== null) {
            $listing->fill(['outside_reference' => $posted->outsideId, 'address' => $posted->address]);
        }
        if ($done === EventListingDue::Cancel) {
            $listing->canceled_at = CarbonImmutable::instance($this->days->now());
        }
        $listing->save();
    }

    /**
     * Record a call that failed and is to be tried again, with its words.
     *
     * @param  EventListing  $listing  The row.
     * @param  string  $words  What went wrong, in words for an admin.
     */
    public function failed(EventListing $listing, string $words): void
    {
        $listing->failure = $words;
        $this->saveDirty($listing);
    }

    /**
     * Record that the place will not take the listing by program, so it waits for a person.
     *
     * @param  EventListing  $listing  The row.
     * @param  string  $words  What the place said, in words for an admin.
     */
    public function byHand(EventListing $listing, string $words): void
    {
        $listing->fill(['by_hand' => true, 'failure' => $words]);
        $this->saveDirty($listing);
    }

    /**
     * Save what changed of a listing, in a transaction of its own; nothing where nothing changed.
     *
     * @param  EventListing  $listing  The row.
     */
    private function saveDirty(EventListing $listing): void
    {
        if ($listing->isDirty()) {
            $this->database->transaction(static function () use ($listing): void {
                $listing->save();
            });
        }
    }

    /**
     * Mark a listing that waits as posted by hand: the place now says what the event says, a cancellation
     * included, from this moment, by whoever marked it. A listing that does not wait is answered as it
     * stands, and nothing is written.
     *
     * @param  EventListing  $listing  The row.
     * @param  ActedBy  $by  Who marked it: a person or an integration key.
     * @param  ?string  $address  The listing's address at the place; null to keep the one known.
     * @return EventListingView|Refusal A refusal with code `unavailable` while its job is sending it to the place past the wait.
     *
     * @throws \LogicException When no transaction is open.
     */
    public function markPosted(EventListing $listing, ActedBy $by, ?string $address): EventListingView|Refusal
    {
        if ($this->database->transactionLevel() === 0) {
            throw new \LogicException('A listing is marked posted inside a transaction.');
        }
        if (! $this->locks->takeForTransaction(self::LOCK.$listing->public_id, self::LOCK_WAIT_SECONDS, $this->database)) {
            return new Refusal(RefusalCode::Unavailable, 'This listing is being sent to its place just now. Try again shortly.', 'The listing\'s job held its lock past the wait.');
        }
        $locked = EventListing::query()->whereKey($listing->id)->lockForUpdate()->firstOrFail();
        $view = $this->viewOf($locked);
        if (! $view->waits() || $view->digest === null) {
            return $view;
        }
        $now = CarbonImmutable::instance($this->days->now());
        $locked->fill([
            'posted_digest' => $view->digest,
            'posted_at' => $now,
            ...$this->keyColumns->columns($by, 'event_listings', 'posted'),
            'failure' => null,
        ]);
        if ($address !== null) {
            $locked->address = $address;
        }
        if ($view->due === EventListingDue::Cancel) {
            $locked->canceled_at = $now;
        }
        $locked->save();

        return $this->viewOf($locked);
    }
}
