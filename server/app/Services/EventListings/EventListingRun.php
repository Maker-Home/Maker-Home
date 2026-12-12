<?php

declare(strict_types=1);

namespace App\Services\EventListings;

use App\Contracts\Capabilities\PublishedEventListing;
use App\Contracts\NamedLock;
use App\Contracts\Notifications\Notifier;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\EventListings\EventListingDue;
use App\Services\Integrations\PluginRegistry;
use App\Services\Notifications\QueuedJobTries;
use App\Support\EventListings\EventListingDestination;
use App\Support\EventListings\EventListingView;
use App\Support\EventListings\ListingNotPostedYet;
use App\Support\EventListings\PreparedListing;
use App\Support\Notifications\MessageNotYetSent;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use App\Support\Refusal;

/**
 * Sends what one listing of an event needs to its destination, once (docs/design.md EVT-13, EVT-38, SLK-5,
 * INT-11, INT-15, P8): the work of a listing's job.
 *
 * Under the lock the listing is worked under, held for the session, what is due is worked out afresh
 * ({@see EventListingRepository}) and one call is made: a post, a change or a cancel. Its idempotency key is the
 * listing's id, its round, the call and the digest of what it says, so a call asked again posts nothing
 * twice, and a job run twice finds nothing due the second time. A publisher is called with the destination's own
 * id for the listing; one whose listing was posted by hand, so it has no id there, waits for a person
 * again. A message transport cannot change what it posted, so each call is a post of its own to the shared
 * destinations an admin set on that post at that transport, with the key as its origin.
 *
 * A destination that cannot take it now (`unavailable`, which a plugin's fault is answered as, or a transport
 * that cannot take the message now) is recorded as failed with its words, and the job is tried again with
 * growing delays; on the job's last try it waits for a person instead, with the words, so nothing is left
 * where no admin looks. Any other refusal, of the plugin or of the registry, says the destination will not take it
 * by program, and the listing waits for a person. A message transport's digest is of its post's own values,
 * so a change its post would not show posts nothing. Nothing here holds the event back.
 */
final readonly class EventListingRun
{
    /** How long a run waits for another run of the same listing to let go before it is tried again. */
    private const float LOCK_WAIT_SECONDS = 10.0;

    /** The words of a listing whose link cannot be made. */
    private const string NO_LINK = 'The frontend\'s address is not set, so a listing has no link to the event\'s page. Set it in the system settings.';

    /** The words of a transport that could not take a post now. */
    private const string NOT_TAKEN = 'The chat service could not take the post just now. It is tried again shortly.';

    /** The words of a listing posted by hand, which a program cannot change or cancel. */
    private const string ONLY_BY_HAND = 'This listing was posted by hand, so it is changed or canceled by hand too.';

    /** What is added to the words of the last failure once the job has no try left. */
    private const string GAVE_UP = ' It was tried several times and is no longer tried. Post it by hand, then mark it posted.';

    /**
     * @param  EventListingRepository  $repository  The listings.
     * @param  EventListingContent  $content  The values of a transport's post.
     * @param  PluginRegistry  $registry  Hands out the publisher.
     * @param  EventListingDestinations  $destinations  The destinations a transport posts to.
     * @param  Notifier  $notifier  Sends a transport's posts.
     * @param  NamedLock  $locks  The lock a listing is worked under.
     * @param  QueuedJobTries  $tries  Whether the job has a try left.
     */
    public function __construct(
        private EventListingRepository $repository,
        private EventListingContent $content,
        private PluginRegistry $registry,
        private EventListingDestinations $destinations,
        private Notifier $notifier,
        private NamedLock $locks,
        private QueuedJobTries $tries,
    ) {}

    /**
     * Send what one listing needs now, if anything.
     *
     * @param  string  $listingId  The listing's public id.
     *
     * @throws ListingNotPostedYet When it could not be sent now and the job has a try left: the job is tried again.
     */
    public function work(string $listingId): void
    {
        $lock = EventListingRepository::LOCK.$listingId;
        if (! $this->locks->acquireForSession($lock, self::LOCK_WAIT_SECONDS)) {
            throw new ListingNotPostedYet('Another run is working the listing.');
        }
        try {
            $listing = $this->repository->find($listingId);
            if ($listing === null) {
                return;
            }
            $view = $this->repository->viewOf($listing);
            if ($view->due === null || $view->destination === null) {
                return;
            }
            if ($view->prepared === null || $view->digest === null) {
                $this->notNow($view, self::NO_LINK);

                return;
            }
            $key = implode('.', [$listing->public_id, (string) $listing->round, $view->due->value, $view->digest]);
            $view->destination->isTransport()
                ? $this->post($view, $view->destination, $view->due, $view->prepared, $view->digest, $key)
                : $this->publish($view, $view->destination, $view->due, $view->prepared, $view->digest, $key);
        } finally {
            $this->locks->releaseForSession($lock);
        }
    }

    /**
     * Make the one call of a publisher. A publisher the registry will not hand out now is tried again where
     * that is `unavailable`, and otherwise waits for a person with the registry's words.
     *
     * @param  EventListingView  $view  The listing.
     * @param  EventListingDestination  $destination  Its destination, a publisher.
     * @param  EventListingDue  $due  What is due.
     * @param  PreparedListing  $prepared  What it says now.
     * @param  string  $digest  The digest of what the destination is sent.
     * @param  string  $key  The call's idempotency key.
     *
     * @throws ListingNotPostedYet When the destination could not take it now and the job has a try left.
     */
    private function publish(EventListingView $view, EventListingDestination $destination, EventListingDue $due, PreparedListing $prepared, string $digest, string $key): void
    {
        $publisher = $this->registry->eventPublisher($destination->plugin);
        if ($publisher instanceof Refusal) {
            $this->refused($view, $publisher);

            return;
        }
        $externalReference = $view->listing->external_reference;
        $request = $prepared->request($key);
        if ($due === EventListingDue::Post) {
            $result = $publisher->publish($request);
        } elseif ($externalReference === null) {
            $this->repository->byHand($view->listing, self::ONLY_BY_HAND);

            return;
        } else {
            $result = $due === EventListingDue::Change ? $publisher->update($externalReference, $request) : $publisher->unpublish($externalReference, $request);
        }
        if ($result instanceof Refusal) {
            $this->refused($view, $result);

            return;
        }
        $this->repository->sent($view->listing, $due, $digest, $result instanceof PublishedEventListing ? $result : null);
    }

    /**
     * Post a transport's notice of the call to each destination an admin set on it at that transport.
     *
     * @param  EventListingView  $view  The listing.
     * @param  EventListingDestination  $destination  Its destination, a transport.
     * @param  EventListingDue  $due  What is due.
     * @param  PreparedListing  $prepared  What it says now.
     * @param  string  $digest  The digest of the post's values.
     * @param  string  $key  The call's idempotency key, the origin of each post.
     *
     * @throws ListingNotPostedYet When the transport could not take a post now and the job has a try left.
     */
    private function post(EventListingView $view, EventListingDestination $destination, EventListingDue $due, PreparedListing $prepared, string $digest, string $key): void
    {
        $notice = match ($due) {
            EventListingDue::Post => EventListingNotices::POSTED,
            EventListingDue::Change => EventListingNotices::CHANGED,
            EventListingDue::Cancel => EventListingNotices::CANCELED,
        };
        $values = $this->content->noticeValues($prepared);
        if ($due === EventListingDue::Cancel) {
            unset($values[EventListingNotices::PLACE]);
        }
        $waiting = false;
        foreach ($this->destinations->destinationsAt($notice, $destination) as $shared) {
            try {
                $this->notifier->send($notice, new NotificationTarget(Recipient::destination($shared), $values), $key);
            } catch (MessageNotYetSent) {
                $waiting = true;
            }
        }
        if ($waiting) {
            $this->notNow($view, self::NOT_TAKEN);

            return;
        }
        $this->repository->sent($view->listing, $due, $digest, null);
    }

    /**
     * Record a refusal of the publisher or of the registry: one that cannot be taken now is tried again,
     * any other waits for a person with its words.
     *
     * @param  EventListingView  $view  The listing.
     * @param  Refusal  $refusal  What was answered.
     *
     * @throws ListingNotPostedYet When the destination could not take it now and the job has a try left.
     */
    private function refused(EventListingView $view, Refusal $refusal): void
    {
        if ($refusal->code === RefusalCode::Unavailable) {
            $this->notNow($view, $refusal->message);

            return;
        }
        $this->repository->byHand($view->listing, $refusal->message);
    }

    /**
     * A listing that could not be sent now: recorded as failed with its words and tried again, or, on the
     * job's last try, left to wait for a person in the queue of listings to post, with the words.
     *
     * @param  EventListingView  $view  The listing.
     * @param  string  $words  What went wrong, in words for an admin.
     *
     * @throws ListingNotPostedYet When the job has a try left.
     */
    private function notNow(EventListingView $view, string $words): void
    {
        if ($this->tries->onLastTry()) {
            $this->repository->byHand($view->listing, $words.self::GAVE_UP);

            return;
        }
        $this->repository->failed($view->listing, $words);

        throw new ListingNotPostedYet($words);
    }
}
