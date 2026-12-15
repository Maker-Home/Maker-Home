<?php

declare(strict_types=1);

namespace App\Support\Tasks;

use App\Enums\SessionListings\SessionListingDue;
use App\Support\PublicId;

/**
 * What a task of the list of listings to post is about (docs/design.md EVT-38, QUE-2, QUE-3): the session,
 * the place it is posted to, and what is due there. Computed when the task is read.
 */
final readonly class SessionListingDetails
{
    /**
     * @param  PublicId  $sessionId  The session's id, the first of its run for a run of repeats.
     * @param  string  $sessionTitle  What the session is called.
     * @param  PublicId  $placeId  The place's id.
     * @param  string  $placeName  The place's name.
     * @param  SessionListingDue  $due  What is due: a post, a change or a cancel.
     */
    public function __construct(
        public PublicId $sessionId,
        public string $sessionTitle,
        public PublicId $placeId,
        public string $placeName,
        public SessionListingDue $due,
    ) {}
}
