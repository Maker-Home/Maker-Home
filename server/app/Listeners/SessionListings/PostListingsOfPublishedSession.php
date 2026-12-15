<?php

declare(strict_types=1);

namespace App\Listeners\SessionListings;

use App\Contracts\Hooks\HookListener;
use App\Enums\Catalogue\HookName;
use App\Jobs\SessionListings\PostSessionListing;
use App\Services\SessionListings\SessionListingRepository;
use App\Services\Sessions\SessionRepository;
use App\Support\Hooks\HookAnnouncement;
use Illuminate\Contracts\Bus\Dispatcher;

/**
 * Posts a session where it is listed (docs/design.md EVT-13, EVT-38, INT-7, P8): the session listings part's listener on `session.published`: the run's listings are written, one for each place it is posted to, the first time the run is published, and a job is pushed for each. It runs in a worker
 * after the change is committed, as the system, and holds nothing of the session back. A hook delivered twice
 * pushes the jobs twice, and each finds nothing due the second time.
 */
final readonly class PostListingsOfPublishedSession implements HookListener
{
    /** The hook it listens on. */
    public const HookName HOOK = HookName::SessionPublished;

    /**
     * @param  SessionRepository  $sessions  Finds the session.
     * @param  SessionListingRepository  $listings  The run's listings.
     * @param  Dispatcher  $jobs  Pushes each listing's job.
     */
    public function __construct(
        private SessionRepository $sessions,
        private SessionListingRepository $listings,
        private Dispatcher $jobs,
    ) {}

    /**
     * Write the run's listings and push a job for each.
     *
     * @param  HookAnnouncement  $hook  The hook; its `sessionId` is the session's public id.
     */
    #[\Override]
    public function handle(HookAnnouncement $hook): void
    {
        $sessionId = $hook->ids['sessionId'] ?? null;
        $session = $sessionId === null ? null : $this->sessions->find($sessionId);
        if ($session === null || $session->private || $session->published_at === null) {
            return;
        }
        foreach ($this->listings->published($session) as $listing) {
            $this->jobs->dispatch(new PostSessionListing($listing->public_id));
        }
    }
}
