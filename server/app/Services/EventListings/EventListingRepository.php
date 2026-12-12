<?php

declare(strict_types=1);

namespace App\Services\EventListings;

use App\Contracts\Capabilities\PublishedEventListing;
use App\Contracts\NamedLock;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\EventListings\EventListingDue;
use App\Enums\EventListings\EventListingStatus;
use App\Enums\Events\EventState;
use App\Enums\Integrations\PluginState;
use App\Models\EventListings\EventListing;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Services\Events\EventDays;
use App\Services\Events\EventRepository;
use App\Services\IntegrationKeys\KeyColumns;
use App\Support\ActedBy;
use App\Support\EventListings\EventListingDestination;
use App\Support\EventListings\EventListingView;
use App\Support\EventListings\ListingNotPostedYet;
use App\Support\EventListings\ListingRun;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * The listings of events at the destinations they are posted to (docs/design.md EVT-13, EVT-38, EVT-15, P6):
 * the one writer of `event_listings`, and the one reader of where each stands.
 *
 * A run of repeats has one listing at a destination, its first event's, and what happens to any event of the run
 * changes it. A row is written before publishing for a destination whoever manages the event chose, and when
 * the run is first published for each destination then, so a destination taken into use later is no place of it.
 * What is due is worked out from the row, the run and what the listing says now: a post where nothing
 * was posted; a change where what was posted differs; a cancel where something was posted and the run is
 * canceled, or the destination is switched off for it.
 * Nothing is due of a run that is over, or at a plugin that is off (INT-15). A listing waits for a person where something is due and its destination takes it
 * only by hand.
 */
final readonly class EventListingRepository
{
    /** The start of the name of the lock a listing is worked under, before its public id. */
    public const string LOCK = 'eventListing.';

    /** How long a change waits for a run of the listing's job to let go. */
    private const float LOCK_WAIT_SECONDS = 10.0;

    /**
     * @param  EventRepository  $events  The events of a run and their meetings.
     * @param  EventDays  $days  The time now.
     * @param  EventListingDestinations  $destinations  The destinations.
     * @param  EventListingOptions  $options  Whether an event is posted to a destination.
     * @param  EventPublisherDefaultRepository  $defaults  Each destination's default by type of event.
     * @param  EventListingContent  $content  What a listing says now.
     * @param  KeyColumns  $keyColumns  Who marked a listing posted.
     * @param  NamedLock  $locks  The lock a listing is worked under.
     * @param  ConnectionResolverInterface  $connections  The transaction a mark is made in. Its default connection is asked at each call.
     */
    public function __construct(
        private EventRepository $events,
        private EventDays $days,
        private EventListingDestinations $destinations,
        private EventListingOptions $options,
        private EventPublisherDefaultRepository $defaults,
        private EventListingContent $content,
        private KeyColumns $keyColumns,
        private NamedLock $locks,
        private ConnectionResolverInterface $connections,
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
     * Write the rows of a run that was published: one for each destination now, at the first event of the run,
     * each with whether it is posted there as that is in force now, so a later change of a destination's default
     * leaves the run as it is. A repeat published while the first event of its run is published adds none,
     * since the run's destinations were fixed when it was published. A row already there keeps its choice.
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

        return $this->connections->connection()->transaction(function () use ($head): array {
            if (! $this->locks->acquireForTransaction(self::LOCK.'run.'.$head->id, self::LOCK_WAIT_SECONDS, $this->connections->connection())) {
                throw new ListingNotPostedYet('Another run is writing the listings of this run.');
            }
            $rows = [];
            foreach (EventListing::query()->where('event_id', $head->id)->orderBy('id')->lockForUpdate()->get() as $row) {
                $rows[$row->plugin_id] = $row;
            }
            foreach ($this->destinations->all() as $destination) {
                $recordId = $destination->plugin->recordId;
                if ($recordId === null) {
                    continue;
                }
                $posted = $this->options->postsTo($head, $destination);
                $listing = $rows[$recordId] ?? null;
                if ($listing === null) {
                    (new EventListing(['event_id' => $head->id, 'plugin_id' => $recordId, 'chosen_posted' => $posted, 'by_hand' => false, 'round' => 1]))->save();
                } elseif ($listing->chosen_posted === null) {
                    $listing->chosen_posted = $posted;
                    $listing->save();
                }
                unset($rows[$recordId]);
            }
            // A destination chosen before publishing that is no destination now is not posted to.
            foreach ($rows as $listing) {
                if ($listing->chosen_posted === null) {
                    $listing->chosen_posted = false;
                    $listing->save();
                }
            }

            return $this->listingsOf($head);
        });
    }

    /**
     * Write what whoever manages an event chose for each destination, onto the listings of its run, at its first
     * event. A destination given null follows its default: until the run is published the choice is taken away,
     * and once it is published the default in force now is written, so a later change of the default leaves
     * it as it is. Before publishing a row is written only for a destination given a choice. Once published, a
     * destination switched back on whose listing was canceled there is posted afresh: its round is raised and
     * what was posted is forgotten. A destination switched off is canceled where it was posted, by its job.
     *
     * @param  Event  $event  The event, the first of its run, locked by the caller.
     * @param  array<int, ?bool>  $choices  What is chosen for each destination, by its plugin's row key; null to follow its default.
     * @return list<EventListing> The listings of a published run whose choice changed, for their jobs.
     *
     * @throws \LogicException When no transaction is open.
     */
    public function choose(Event $event, array $choices): array
    {
        if ($this->connections->connection()->transactionLevel() === 0) {
            throw new \LogicException('A choice of destinations is written inside a transaction.');
        }
        $published = $event->published_at !== null;
        $rows = [];
        foreach (EventListing::query()->where('event_id', $event->id)->orderBy('id')->lockForUpdate()->get() as $row) {
            $rows[$row->plugin_id] = $row;
        }
        $changed = [];
        foreach ($choices as $recordId => $chosen) {
            if ($published && $chosen === null) {
                $chosen = $this->defaults->posts($recordId, EventListingOptions::typeOf($event));
            }
            $listing = $rows[$recordId] ?? null;
            if ($listing === null) {
                if ($chosen !== null && ! $published) {
                    (new EventListing(['event_id' => $event->id, 'plugin_id' => $recordId, 'chosen_posted' => $chosen, 'by_hand' => false, 'round' => 1]))->save();
                }

                continue;
            }
            if ($listing->chosen_posted === $chosen) {
                continue;
            }
            $listing->chosen_posted = $chosen;
            if ($published && $chosen === true && $listing->canceled_at !== null) {
                $listing->fill([
                    'external_reference' => null,
                    'url' => null,
                    'posted_digest' => null,
                    'posted_at' => null,
                    'posted_by_person_id' => null,
                    'posted_by_integration_key_id' => null,
                    'canceled_at' => null,
                    'by_hand' => false,
                    'failure' => null,
                    'round' => $listing->round + 1,
                ]);
            }
            $listing->save();
            if ($published) {
                $changed[] = $listing;
            }
        }

        return $changed;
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
     * The listing of an event's run at a destination, by the destination's id; null where the run has none there.
     *
     * @param  Event  $event  The event, or any event of its run.
     * @param  string  $placeId  The destination's plugin's public id.
     */
    public function atPlace(Event $event, string $placeId): ?EventListing
    {
        foreach ($this->listingsOf($event) as $listing) {
            if ($this->destinations->ofRecord($listing->plugin_id)?->id()->value === $placeId) {
                return $listing;
            }
        }

        return null;
    }

    /**
     * The listings that may wait for a person: those whose destination takes them only by hand.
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
        $destination = $this->destinations->ofRecord($listing->plugin_id);
        $prepared = $this->content->of($run);
        $digest = $destination === null || $prepared === null ? null : $this->content->digestAt($destination, $prepared);
        $due = $destination === null ? null : $this->dueOf($listing, $run, $digest, $destination);

        return new EventListingView($listing, $destination, $run, $prepared, $digest, $due, self::statusOf($listing, $due));
    }

    /**
     * What a listing needs at its destination now; null for nothing.
     *
     * @param  EventListing  $listing  The row.
     * @param  ListingRun  $run  The event's run.
     * @param  ?string  $digest  The digest of what the destination would show now; null while it cannot be said.
     * @param  EventListingDestination  $destination  Its destination.
     */
    private function dueOf(EventListing $listing, ListingRun $run, ?string $digest, EventListingDestination $destination): ?EventListingDue
    {
        if ($listing->canceled_at !== null || $run->over || $destination->plugin->state !== PluginState::InUse) {
            return null;
        }
        if ($run->canceled() || ! $this->options->postsTo($run->head, $destination)) {
            return $listing->posted_at === null ? null : EventListingDue::Cancel;
        }
        if ($listing->posted_digest === null) {
            return EventListingDue::Post;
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
     * Record that the destination now says what the listing says, after a call that went through: a post, with
     * the destination's id for it and its address there, a change, or a cancel. The system posted it, so it names
     * nobody, and it no longer waits for a person. The row is read again under its lock first: where a
     * person or a key marked it posted while the call was out, their marking stands, and only what the
     * destination answered for a post is kept beside it.
     *
     * @param  EventListing  $listing  The row, as it was read before the call.
     * @param  EventListingDue  $done  What was done.
     * @param  string  $digest  The digest of what the destination was sent.
     * @param  ?PublishedEventListing  $posted  What a publisher answered for a post; null for anything else.
     */
    public function sent(EventListing $listing, EventListingDue $done, string $digest, ?PublishedEventListing $posted): void
    {
        $this->connections->connection()->transaction(function () use ($listing, $done, $digest, $posted): void {
            $fresh = EventListing::query()->whereKey($listing->id)->lockForUpdate()->firstOrFail();
            $marked = ($fresh->posted_by_person_id !== null || $fresh->posted_by_integration_key_id !== null)
                && $fresh->posted_at?->format('Y-m-d H:i:s.u') !== $listing->posted_at?->format('Y-m-d H:i:s.u');
            if (! $marked) {
                $this->writeSent($fresh, $done, $digest, $posted);
                $listing->setRawAttributes($fresh->getAttributes(), true);

                return;
            }
            if ($posted !== null) {
                $fresh->external_reference = $posted->externalId;
                $fresh->url ??= $posted->url;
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
     * @param  string  $digest  The digest of what the destination was sent.
     * @param  ?PublishedEventListing  $posted  What a publisher answered for a post; null for anything else.
     */
    private function writeSent(EventListing $listing, EventListingDue $done, string $digest, ?PublishedEventListing $posted): void
    {
        $listing->fill([
            'posted_digest' => $digest,
            'posted_at' => CarbonImmutable::instance($this->days->now()),
            ...$this->keyColumns->columns(ActedBy::system(), 'event_listings', 'posted'),
            'by_hand' => false,
            'failure' => null,
        ]);
        if ($posted !== null) {
            $listing->fill(['external_reference' => $posted->externalId, 'url' => $posted->url]);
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
     * Record that the destination will not take the listing by program, so it waits for a person.
     *
     * @param  EventListing  $listing  The row.
     * @param  string  $words  What the destination said, in words for an admin.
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
            $this->connections->connection()->transaction(static function () use ($listing): void {
                $listing->save();
            });
        }
    }

    /**
     * Mark a listing that waits as posted by hand: the destination now says what the event says, a cancellation
     * included, from this moment, by whoever marked it. A listing that does not wait is answered as it
     * stands, and nothing is written.
     *
     * @param  EventListing  $listing  The row.
     * @param  ActedBy  $by  Who marked it: a person or an integration key.
     * @param  ?string  $url  The listing's address at the destination; null to keep the one known.
     * @return EventListingView|Refusal A refusal with code `unavailable` while its job is sending it to the destination past the wait.
     *
     * @throws \LogicException When no transaction is open.
     */
    public function markPosted(EventListing $listing, ActedBy $by, ?string $url): EventListingView|Refusal
    {
        if ($this->connections->connection()->transactionLevel() === 0) {
            throw new \LogicException('A listing is marked posted inside a transaction.');
        }
        if (! $this->locks->acquireForTransaction(self::LOCK.$listing->public_id, self::LOCK_WAIT_SECONDS, $this->connections->connection())) {
            return new Refusal(RefusalCode::Unavailable, 'This listing is being sent to its destination just now. Try again shortly.', 'The listing\'s job held its lock past the wait.');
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
        if ($url !== null) {
            $locked->url = $url;
        }
        if ($view->due === EventListingDue::Cancel) {
            $locked->canceled_at = $now;
        }
        $locked->save();

        return $this->viewOf($locked);
    }
}
