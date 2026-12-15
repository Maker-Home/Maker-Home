<?php

declare(strict_types=1);

namespace App\Services\SessionListings;

use App\Contracts\Capabilities\PublishedSessionListing;
use App\Contracts\NamedLock;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\PluginState;
use App\Enums\SessionListings\SessionListingDue;
use App\Enums\SessionListings\SessionListingStatus;
use App\Enums\Sessions\SessionState;
use App\Models\SessionListings\SessionListing;
use App\Models\Sessions\Session;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\Sessions\SessionDays;
use App\Services\Sessions\SessionRepository;
use App\Support\ActedBy;
use App\Support\Refusal;
use App\Support\SessionListings\ListingNotPostedYet;
use App\Support\SessionListings\ListingRun;
use App\Support\SessionListings\SessionListingDestination;
use App\Support\SessionListings\SessionListingView;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * The listings of sessions at the destinations they are posted to (docs/design.md EVT-13, EVT-38, EVT-15, P6):
 * the one writer of `session_listings`, and the one reader of where each stands.
 *
 * A run of repeats has one listing at a destination, its first session's, and what happens to any session of the run
 * changes it. A row is written before publishing for a destination whoever manages the session chose, and when
 * the run is first published for each destination then, so a destination taken into use later is no place of it.
 * What is due is worked out from the row, the run and what the listing says now: a post where nothing
 * was posted; a change where what was posted differs; a cancel where something was posted and the run is
 * canceled, or the destination is switched off for it.
 * Nothing is due of a run that is over, or at a plugin that is off (INT-15). A listing waits for a person where something is due and its destination takes it
 * only by hand.
 */
final readonly class SessionListingRepository
{
    /** The start of the name of the lock a listing is worked under, before its public id. */
    public const string LOCK = 'sessionListing.';

    /** How long a change waits for a run of the listing's job to let go. */
    private const float LOCK_WAIT_SECONDS = 10.0;

    /**
     * @param  SessionRepository  $sessions  The sessions of a run, and whether each is over.
     * @param  SessionDays  $days  The time now.
     * @param  SessionListingDestinations  $destinations  The destinations.
     * @param  SessionListingOptions  $options  Whether a session is posted to a destination.
     * @param  SessionPublisherDefaultRepository  $defaults  Each destination's default by type of session.
     * @param  SessionListingContent  $content  What a listing says now.
     * @param  KeyColumns  $keyColumns  Who marked a listing posted.
     * @param  NamedLock  $locks  The lock a listing is worked under.
     * @param  ConnectionResolverInterface  $connections  The transaction a mark is made in. Its default connection is asked at each call.
     */
    public function __construct(
        private SessionRepository $sessions,
        private SessionDays $days,
        private SessionListingDestinations $destinations,
        private SessionListingOptions $options,
        private SessionPublisherDefaultRepository $defaults,
        private SessionListingContent $content,
        private KeyColumns $keyColumns,
        private NamedLock $locks,
        private ConnectionResolverInterface $connections,
    ) {}

    /**
     * The run a session is of, as its listing sees it.
     *
     * @param  Session  $session  The session, or any session of its run.
     *
     * @throws \LogicException When a repeat names a first session that is not on record.
     */
    public function runOf(Session $session): ListingRun
    {
        $headKey = $session->first_of_run_session_id ?? $session->id;
        $sessions = array_values(Session::query()->where('id', $headKey)->orWhere('first_of_run_session_id', $headKey)->orderBy('id')->get()->all());
        $head = null;
        foreach ($sessions as $each) {
            $head = $each->id === $headKey ? $each : $head;
        }
        if (! $head instanceof Session) {
            throw new \LogicException('A repeat names the first event of its run, which is on record.');
        }
        $published = [];
        $standing = [];
        foreach ($sessions as $each) {
            if ($each->published_at !== null && ! $each->private) {
                $published[] = $each;
            }
            if ($each->state() === SessionState::Published) {
                $standing[] = $each;
            }
        }
        usort($standing, static fn (Session $one, Session $other): int => [$one->starts_at, $one->id] <=> [$other->starts_at, $other->id]);
        $over = $published !== [] && array_filter($published, fn (Session $one): bool => ! $this->sessions->isOver($one)) === [];

        return new ListingRun($head, $standing, $over, count($sessions) > 1);
    }

    /**
     * Write the rows of a run that was published: one for each destination now, at the first session of the run,
     * each with whether it is posted there as that is in force now, so a later change of a destination's default
     * leaves the run as it is. A repeat published while the first session of its run is published adds none,
     * since the run's destinations were fixed when it was published. A row already there keeps its choice.
     *
     * @param  Session  $session  The session published.
     * @return list<SessionListing> The run's listings, every one.
     *
     * @throws ListingNotPostedYet When another run holds the run's listings past the wait: the listener is tried again.
     */
    public function published(Session $session): array
    {
        $run = $this->runOf($session);
        $head = $run->head;
        if ($session->id !== $head->id && $head->state() === SessionState::Published) {
            return $this->listingsOf($head);
        }

        return $this->connections->connection()->transaction(function () use ($head): array {
            if (! $this->locks->acquireForTransaction(self::LOCK.'run.'.$head->id, self::LOCK_WAIT_SECONDS, $this->connections->connection())) {
                throw new ListingNotPostedYet('Another run is writing the listings of this run.');
            }
            $rows = [];
            foreach (SessionListing::query()->where('session_id', $head->id)->orderBy('id')->lockForUpdate()->get() as $row) {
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
                    (new SessionListing(['session_id' => $head->id, 'plugin_id' => $recordId, 'chosen_posted' => $posted, 'by_hand' => false, 'round' => 1]))->save();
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
     * Write what whoever manages a session chose for each destination, onto the listings of its run, at its first
     * session. A destination given null follows its default: until the run is published the choice is taken away,
     * and once it is published the default in force now is written, so a later change of the default leaves
     * it as it is. Before publishing a row is written only for a destination given a choice. Once published, a
     * destination switched back on whose listing was canceled there is posted afresh: its round is raised and
     * what was posted is forgotten. A destination switched off is canceled where it was posted, by its job.
     *
     * @param  Session  $session  The session, the first of its run, locked by the caller.
     * @param  array<int, ?bool>  $choices  What is chosen for each destination, by its plugin's row key; null to follow its default.
     * @return list<SessionListing> The listings of a published run whose choice changed, for their jobs.
     *
     * @throws \LogicException When no transaction is open.
     */
    public function choose(Session $session, array $choices): array
    {
        if ($this->connections->connection()->transactionLevel() === 0) {
            throw new \LogicException('A choice of destinations is written inside a transaction.');
        }
        $published = $session->published_at !== null;
        $rows = [];
        foreach (SessionListing::query()->where('session_id', $session->id)->orderBy('id')->lockForUpdate()->get() as $row) {
            $rows[$row->plugin_id] = $row;
        }
        $changed = [];
        foreach ($choices as $recordId => $chosen) {
            if ($published && $chosen === null) {
                $chosen = $this->defaults->posts($recordId, SessionListingOptions::typeOf($session));
            }
            $listing = $rows[$recordId] ?? null;
            if ($listing === null) {
                if ($chosen !== null && ! $published) {
                    (new SessionListing(['session_id' => $session->id, 'plugin_id' => $recordId, 'chosen_posted' => $chosen, 'by_hand' => false, 'round' => 1]))->save();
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
     * The listings of a run, by its first session.
     *
     * @param  Session  $session  The session, or any session of its run.
     * @return list<SessionListing> In the order they were written.
     */
    public function listingsOf(Session $session): array
    {
        return array_values(SessionListing::query()->where('session_id', $session->first_of_run_session_id ?? $session->id)->orderBy('id')->get()->all());
    }

    /**
     * A listing by its public id; null for none.
     *
     * @param  string  $publicId  The id.
     */
    public function find(string $publicId): ?SessionListing
    {
        return SessionListing::query()->where('public_id', $publicId)->first();
    }

    /**
     * The listing of a session's run at a destination, by the destination's id; null where the run has none there.
     *
     * @param  Session  $session  The session, or any session of its run.
     * @param  string  $placeId  The destination's plugin's public id.
     */
    public function atPlace(Session $session, string $placeId): ?SessionListing
    {
        foreach ($this->listingsOf($session) as $listing) {
            if ($this->destinations->ofRecord($listing->plugin_id)?->id()->value === $placeId) {
                return $listing;
            }
        }

        return null;
    }

    /**
     * The listings that may wait for a person: those whose destination takes them only by hand.
     *
     * @return list<SessionListingView> Those that wait, the oldest first.
     */
    public function waiting(): array
    {
        $views = [];
        foreach (SessionListing::query()->where('by_hand', true)->whereNull('canceled_at')->orderBy('updated_at')->orderBy('id')->get() as $listing) {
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
     * @param  SessionListing  $listing  The row.
     *
     * @throws \LogicException When it names a session that is not on record.
     */
    public function viewOf(SessionListing $listing): SessionListingView
    {
        $session = Session::query()->whereKey($listing->session_id)->first() ?? throw new \LogicException('A listing names an event on record.');
        $run = $this->runOf($session);
        $destination = $this->destinations->ofRecord($listing->plugin_id);
        $prepared = $this->content->of($run);
        $digest = $destination === null || $prepared === null ? null : $this->content->digestAt($destination, $prepared);
        $due = $destination === null ? null : $this->dueOf($listing, $run, $digest, $destination);

        return new SessionListingView($listing, $destination, $run, $prepared, $digest, $due, self::statusOf($listing, $due));
    }

    /**
     * What a listing needs at its destination now; null for nothing.
     *
     * @param  SessionListing  $listing  The row.
     * @param  ListingRun  $run  The session's run.
     * @param  ?string  $digest  The digest of what the destination would show now; null while it cannot be said.
     * @param  SessionListingDestination  $destination  Its destination.
     */
    private function dueOf(SessionListing $listing, ListingRun $run, ?string $digest, SessionListingDestination $destination): ?SessionListingDue
    {
        if ($listing->canceled_at !== null || $run->over || $destination->plugin->state !== PluginState::InUse) {
            return null;
        }
        if ($run->canceled() || ! $this->options->postsTo($run->head, $destination)) {
            return $listing->posted_at === null ? null : SessionListingDue::Cancel;
        }
        if ($listing->posted_digest === null) {
            return SessionListingDue::Post;
        }

        return $digest !== null && $digest !== $listing->posted_digest ? SessionListingDue::Change : null;
    }

    /**
     * Where a listing stands, from its row and what is due.
     *
     * @param  SessionListing  $listing  The row.
     * @param  ?SessionListingDue  $due  What is due.
     */
    private static function statusOf(SessionListing $listing, ?SessionListingDue $due): SessionListingStatus
    {
        return match (true) {
            $listing->canceled_at !== null => SessionListingStatus::Canceled,
            $due === null => $listing->posted_at === null ? SessionListingStatus::NotPosted : SessionListingStatus::Posted,
            $listing->by_hand => SessionListingStatus::Waiting,
            $listing->failure !== null => SessionListingStatus::Failed,
            default => SessionListingStatus::Pending,
        };
    }

    /**
     * Record that the destination now says what the listing says, after a call that went through: a post, with
     * the destination's id for it and its address there, a change, or a cancel. The system posted it, so it names
     * nobody, and it no longer waits for a person. The row is read again under its lock first: where a
     * person or a key marked it posted while the call was out, their marking stands, and only what the
     * destination answered for a post is kept beside it.
     *
     * @param  SessionListing  $listing  The row, as it was read before the call.
     * @param  SessionListingDue  $done  What was done.
     * @param  string  $digest  The digest of what the destination was sent.
     * @param  ?PublishedSessionListing  $posted  What a publisher answered for a post; null for anything else.
     */
    public function sent(SessionListing $listing, SessionListingDue $done, string $digest, ?PublishedSessionListing $posted): void
    {
        $this->connections->connection()->transaction(function () use ($listing, $done, $digest, $posted): void {
            $fresh = SessionListing::query()->whereKey($listing->id)->lockForUpdate()->firstOrFail();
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
     * @param  SessionListing  $listing  The row.
     * @param  SessionListingDue  $done  What was done.
     * @param  string  $digest  The digest of what the destination was sent.
     * @param  ?PublishedSessionListing  $posted  What a publisher answered for a post; null for anything else.
     */
    private function writeSent(SessionListing $listing, SessionListingDue $done, string $digest, ?PublishedSessionListing $posted): void
    {
        $listing->fill([
            'posted_digest' => $digest,
            'posted_at' => CarbonImmutable::instance($this->days->now()),
            ...$this->keyColumns->columns(ActedBy::system(), 'session_listings', 'posted'),
            'by_hand' => false,
            'failure' => null,
        ]);
        if ($posted !== null) {
            $listing->fill(['external_reference' => $posted->externalId, 'url' => $posted->url]);
        }
        if ($done === SessionListingDue::Cancel) {
            $listing->canceled_at = CarbonImmutable::instance($this->days->now());
        }
        $listing->save();
    }

    /**
     * Record a call that failed and is to be tried again, with its words.
     *
     * @param  SessionListing  $listing  The row.
     * @param  string  $words  What went wrong, in words for an admin.
     */
    public function failed(SessionListing $listing, string $words): void
    {
        $listing->failure = $words;
        $this->saveDirty($listing);
    }

    /**
     * Record that the destination will not take the listing by program, so it waits for a person.
     *
     * @param  SessionListing  $listing  The row.
     * @param  string  $words  What the destination said, in words for an admin.
     */
    public function byHand(SessionListing $listing, string $words): void
    {
        $listing->fill(['by_hand' => true, 'failure' => $words]);
        $this->saveDirty($listing);
    }

    /**
     * Save what changed of a listing, in a transaction of its own; nothing where nothing changed.
     *
     * @param  SessionListing  $listing  The row.
     */
    private function saveDirty(SessionListing $listing): void
    {
        if ($listing->isDirty()) {
            $this->connections->connection()->transaction(static function () use ($listing): void {
                $listing->save();
            });
        }
    }

    /**
     * Mark a listing that waits as posted by hand: the destination now says what the session says, a cancellation
     * included, from this moment, by whoever marked it. A listing that does not wait is answered as it
     * stands, and nothing is written.
     *
     * @param  SessionListing  $listing  The row.
     * @param  ActedBy  $by  Who marked it: a person or an integration key.
     * @param  ?string  $url  The listing's address at the destination; null to keep the one known.
     * @return SessionListingView|Refusal A refusal with code `unavailable` while its job is sending it to the destination past the wait.
     *
     * @throws \LogicException When no transaction is open.
     */
    public function markPosted(SessionListing $listing, ActedBy $by, ?string $url): SessionListingView|Refusal
    {
        if ($this->connections->connection()->transactionLevel() === 0) {
            throw new \LogicException('A listing is marked posted inside a transaction.');
        }
        if (! $this->locks->acquireForTransaction(self::LOCK.$listing->public_id, self::LOCK_WAIT_SECONDS, $this->connections->connection())) {
            return new Refusal(RefusalCode::Unavailable, 'This listing is being sent to its destination just now. Try again shortly.', 'The listing\'s job held its lock past the wait.');
        }
        $locked = SessionListing::query()->whereKey($listing->id)->lockForUpdate()->firstOrFail();
        $view = $this->viewOf($locked);
        if (! $view->waits() || $view->digest === null) {
            return $view;
        }
        $now = CarbonImmutable::instance($this->days->now());
        $locked->fill([
            'posted_digest' => $view->digest,
            'posted_at' => $now,
            ...$this->keyColumns->columns($by, 'session_listings', 'posted'),
            'failure' => null,
        ]);
        if ($url !== null) {
            $locked->url = $url;
        }
        if ($view->due === SessionListingDue::Cancel) {
            $locked->canceled_at = $now;
        }
        $locked->save();

        return $this->viewOf($locked);
    }
}
