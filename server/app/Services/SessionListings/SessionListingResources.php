<?php

declare(strict_types=1);

namespace App\Services\SessionListings;

use App\Enums\SessionListings\SessionListingStatus;
use App\Http\Resources\Reference;
use App\Http\Resources\SessionListings\PreparedSessionListing;
use App\Http\Resources\SessionListings\SessionListing as SessionListingResource;
use App\Models\Integrations\PluginRecord;
use App\Models\People\Person;
use App\Models\Sessions\Session;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Support\SessionListings\SessionListingView;

/**
 * The answers of session listings (docs/design.md EVT-13, EVT-38, EVT-15): each with its destination, whether the
 * session is posted there, where it stands and what is due now, who marked it posted, and what to post by
 * hand while it waits for a person. A destination whose plugin's folder is gone is named as its record names it.
 *
 * A session's listings are one for each destination it has: until its run is published every destination a session can
 * be posted to now, each not posted yet and saying whether it would be; once published the listings of
 * its run. A repeat answers its run's. All are in the order of the destinations' names.
 */
final readonly class SessionListingResources
{
    /**
     * @param  IntegrationKeyService  $keys  The id of a key that marked one posted.
     * @param  SessionListingRepository  $repository  The listings of a run, each as it stands.
     * @param  SessionListingDestinations  $destinations  The destinations a session can be posted to now.
     * @param  SessionListingOptions  $options  Whether a session is posted to each.
     */
    public function __construct(
        private IntegrationKeyService $keys,
        private SessionListingRepository $repository,
        private SessionListingDestinations $destinations,
        private SessionListingOptions $options,
    ) {}

    /**
     * The answer for a listing as it stands.
     *
     * @param  SessionListingView  $view  The listing.
     *
     * @throws \LogicException When the listing names a plugin that is not on record.
     */
    public function of(SessionListingView $view): SessionListingResource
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

        return new SessionListingResource(
            $publisher,
            $this->options->postsAt($view->run->head, $listing->plugin_id),
            $view->status,
            $view->due,
            $listing->url,
            $listing->posted_at,
            $person instanceof Person ? Reference::of($person) : null,
            $keyId,
            $listing->failure,
            $view->waits() && $view->prepared !== null ? PreparedSessionListing::of($view->prepared) : null,
        );
    }

    /**
     * The listings of each session, each session's run's for a repeat, worked out once for each run.
     *
     * @param  list<Session>  $sessions  The sessions.
     * @return array<int, list<SessionListingResource>> By the session's row key.
     */
    public function ofSessions(array $sessions): array
    {
        $runs = [];
        $resources = [];
        foreach ($sessions as $session) {
            $headKey = $session->first_of_run_session_id ?? $session->id;
            if (! array_key_exists($headKey, $runs)) {
                $head = $headKey === $session->id ? $session : (Session::query()->whereKey($headKey)->first() ?? $session);
                $runs[$headKey] = $this->ofRun($head);
            }
            $resources[$session->id] = $runs[$headKey];
        }

        return $resources;
    }

    /**
     * The listings of a run, by its first session.
     *
     * @param  Session  $head  The first session of the run.
     * @return list<SessionListingResource> In the order of the destinations' names.
     */
    private function ofRun(Session $head): array
    {
        $resources = [];
        if ($head->published_at !== null) {
            foreach ($this->repository->listingsOf($head) as $listing) {
                $resources[] = $this->of($this->repository->viewOf($listing));
            }
        } else {
            foreach ($this->destinations->all() as $destination) {
                $resources[] = new SessionListingResource(Reference::of($destination), $this->options->postsTo($head, $destination), SessionListingStatus::NotPosted, null, null, null, null, null, null, null);
            }
        }
        usort($resources, static fn (SessionListingResource $one, SessionListingResource $other): int => strcmp($one->publisher->name, $other->publisher->name));

        return $resources;
    }
}
