<?php

declare(strict_types=1);

namespace App\Support\SessionListings;

use App\Contracts\Capabilities\SessionListingDate;
use App\Contracts\Capabilities\SessionListingPicture;
use App\Contracts\Capabilities\SessionListingRequest;
use App\Enums\Sessions\SessionRegistration;

/**
 * What a listing of a session says now (docs/design.md EVT-13, EVT-38, EVT-2), as a visitor reads the
 * session, with the digest of exactly that. Nothing of a person is in it.
 */
final readonly class PreparedListing
{
    /**
     * @param  string  $title  The session's title.
     * @param  string  $text  What the listing says of the session, as plain text.
     * @param  string  $link  The address of the session's page here.
     * @param  list<SessionListingDate>  $dates  The dates it names, in time order.
     * @param  string  $location  Where it is, in words; empty where a visitor is not told.
     * @param  SessionRegistration  $registration  How a person comes.
     * @param  string  $digest  The digest of all of the above, the picture by its id.
     * @param  ?SessionListingPicture  $picture  The session's picture; null for none, and where a visitor is not
     *                                           given it.
     */
    public function __construct(
        public string $title,
        public string $text,
        public string $link,
        public array $dates,
        public string $location,
        public SessionRegistration $registration,
        public string $digest,
        public ?SessionListingPicture $picture = null,
    ) {}

    /**
     * The request a publisher is handed for one call.
     *
     * @param  string  $idempotencyKey  The call's key, made from the listing it serves.
     */
    public function request(string $idempotencyKey): SessionListingRequest
    {
        return new SessionListingRequest($idempotencyKey, $this->title, $this->text, $this->link, $this->dates, $this->location, $this->registration, $this->picture);
    }
}
