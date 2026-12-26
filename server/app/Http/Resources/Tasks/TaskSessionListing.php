<?php

declare(strict_types=1);

namespace App\Http\Resources\Tasks;

use App\Enums\SessionListings\SessionListingDue;
use App\Http\Resources\Reference;
use App\Support\Contract\Example;
use App\Support\Contract\References;
use App\Support\Tasks\SessionListingDetails;

/**
 * What a listing to post by hand is, as the API gives it on a task of the list of listings to post
 * (EVT-38): its session, its place and what is due there.
 */
#[Example(['due' => 'post'])]
final readonly class TaskSessionListing
{
    /**
     * @param  Reference  $session  The session's id, the first of its run for a run of repeats.
     * @param  Reference  $publisher  The place it is posted to.
     * @param  SessionListingDue  $due  What is due there: a post, a change or a cancel.
     */
    public function __construct(
        #[References('session')] public Reference $session,
        #[References('sessionPublisher')] public Reference $publisher,
        public SessionListingDue $due,
    ) {}

    /**
     * The answer for what a listing is.
     *
     * @param  SessionListingDetails  $facts  What the task list found.
     */
    public static function of(SessionListingDetails $facts): self
    {
        return new self(Reference::byId($facts->sessionId, $facts->sessionTitle), Reference::byId($facts->placeId, $facts->placeName), $facts->due);
    }
}
