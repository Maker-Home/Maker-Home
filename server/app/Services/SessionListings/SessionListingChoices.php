<?php

declare(strict_types=1);

namespace App\Services\SessionListings;

use App\Enums\Catalogue\RefusalCode;
use App\Jobs\SessionListings\PostSessionListing;
use App\Models\Sessions\Session;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use App\Support\SessionListings\ListingChoice;
use Illuminate\Contracts\Bus\Dispatcher;

/**
 * Where whoever manages a session chose to post it (docs/design.md EVT-13, EVT-38, EVT-15): the choices are
 * sent whole, each destination at most once, and replace every choice before; a destination left out follows its
 * default. A session's options are every destination a session can be posted to now until its run is published, and
 * afterwards the destinations of its run's listings, so a destination taken into use later is no option of it. A repeat
 * is posted with the first session of its run and takes no choice of its own. A new session takes the choices
 * of the session it starts from where it is sent none. A choice that changes on a published run pushes the
 * listing's job, which cancels it where the destination was switched off and posts it afresh where it was
 * switched back on.
 */
final readonly class SessionListingChoices
{
    /**
     * @param  SessionListingDestinations  $destinations  The destinations a session can be posted to now.
     * @param  SessionListingRepository  $repository  The listings, their one writer.
     * @param  Dispatcher  $jobs  Pushes the job of a listing whose choice changed.
     */
    public function __construct(
        private SessionListingDestinations $destinations,
        private SessionListingRepository $repository,
        private Dispatcher $jobs,
    ) {}

    /**
     * A session read again under its lock, so it is neither published nor changed while its choices are
     * checked and written; to be called in a transaction.
     *
     * @param  Session  $session  The session.
     */
    public function locked(Session $session): Session
    {
        return Session::query()->whereKey($session->id)->lockForUpdate()->firstOrFail();
    }

    /**
     * Why choices cannot be written for a session; null where they can.
     *
     * @param  ?Session  $session  The session, read under its lock; null for a new session.
     * @param  list<ListingChoice>  $choices  The choices sent.
     * @return ?Refusal A refusal: `invalidArgument` naming `listingChoices` for a repeat; `unknownReference` naming
     *                  the choice whose destination is no option of the session.
     */
    public function refusal(?Session $session, array $choices): ?Refusal
    {
        if ($session?->first_of_run_session_id !== null) {
            return StandardRefusals::invalidArgument(['listingChoices' => 'Posted with the first event of its run.'], 'A repeat is posted with the first event of its run.');
        }
        $options = $this->options($session);
        foreach ($choices as $index => $choice) {
            if (! array_key_exists($choice->publisherId, $options)) {
                return new Refusal(RefusalCode::UnknownReference, 'That names nothing on record that is in use.', "listingChoices.{$index}.publisherId names no destination this event can be posted to.", ["listingChoices.{$index}.publisherId" => 'No destination this event can be posted to has that id.']);
            }
        }

        return null;
    }

    /**
     * Write a session's choices, sent whole, in the open transaction, after {@see Refusal()} found none.
     *
     * @param  Session  $session  The session, the first of its run, locked.
     * @param  list<ListingChoice>  $choices  The choices sent.
     */
    public function write(Session $session, array $choices): void
    {
        $wanted = [];
        if ($session->published_at === null) {
            // A choice kept for a destination that is no destination now is taken away with the rest.
            foreach ($this->repository->listingsOf($session) as $listing) {
                $wanted[$listing->plugin_id] = null;
            }
        }
        $options = $this->options($session);
        foreach ($options as $recordId) {
            $wanted[$recordId] = null;
        }
        foreach ($choices as $choice) {
            $wanted[$options[$choice->publisherId]] = $choice->posted;
        }
        foreach ($this->repository->choose($session, $wanted) as $listing) {
            $this->jobs->dispatch(new PostSessionListing($listing->public_id));
        }
    }

    /**
     * Give a new session the choices of the session it starts from, its run's for a repeat, for each destination that
     * is still an option, in the open transaction.
     *
     * @param  Session  $session  The new session, a draft.
     * @param  Session  $from  The session it starts from.
     */
    public function copy(Session $session, Session $from): void
    {
        $options = array_flip($this->options($session));
        $wanted = [];
        foreach ($this->repository->listingsOf($from) as $listing) {
            if ($listing->chosen_posted !== null && array_key_exists($listing->plugin_id, $options)) {
                $wanted[$listing->plugin_id] = $listing->chosen_posted;
            }
        }
        $this->repository->choose($session, $wanted);
    }

    /**
     * The destinations that are options of a session, by their id: every destination now until its run is published,
     * and afterwards those of its listings that are destinations still.
     *
     * @param  ?Session  $session  The session; null for a new session.
     * @return array<string, int> Each destination's plugin's row key, by the destination's id.
     */
    private function options(?Session $session): array
    {
        $options = [];
        if ($session !== null && $session->published_at !== null) {
            foreach ($this->repository->listingsOf($session) as $listing) {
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
